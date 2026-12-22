#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Privacy-aware BI analytics (cohorts, retention, LTV): `recipe.privacy` + the guard in `BiRecipeEngine`.
 * - `month_diff` expression (cohort offset) and period markers in `where`;
 * - the validator accepts a sane `privacy` block and rejects the rest (k < 2, no subject, pivot sections);
 * - the guard: a frame with a per-person column or without the k column is refused, small groups are dropped,
 *   the instance floor `[bi] k_min_floor` can raise k but a recipe cannot lower it;
 * - end to end on a throwaway table of synthetic visits: the shipped recipes `client_retention_cohorts` and
 *   `client_ltv_repeat` compute correct numbers, groups below k never appear, and neither the result nor its
 *   JSON contains a client id (scanner);
 * - the shipped recipes are valid and declare privacy.
 * Only a temporary base_zz_* table and a temp config are used.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";

        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

if (!class_exists('BiRecipeEngine')) {
    echo "SKIP bi module is not loaded\n";
    exit(0);
}

$root = dirname(__DIR__);
$realCfg = Config::path();
$tmp = sys_get_temp_dir() . '/fs-sec-analytics-' . bin2hex(random_bytes(4));
mkdir($tmp . '/modules', 0755, true);
$table = 'base_zz_bi_priv';
$pdo = Database::pdo();

$setFloor = static function (string $floor) use ($tmp): void {
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n[bi]\nk_min_floor={$floor}\n");
    Config::load($tmp . '/config.ini');
};

try {
    // --- expression + period marker -----------------------------------------------------------------
    $jan = (int)mktime(12, 0, 0, 1, 15, 2030);
    $apr = (int)mktime(12, 0, 0, 4, 2, 2030);
    $next = (int)mktime(12, 0, 0, 2, 1, 2031);
    $assert(BiExpr::eval(['month_diff' => [['lit' => $apr], ['lit' => $jan]]], []) === 3, 'month_diff: whole calendar months (Apr - Jan = 3)');
    $assert(BiExpr::eval(['month_diff' => [['lit' => $next], ['lit' => $jan]]], []) === 13, 'month_diff crosses the year boundary');
    $assert(BiExpr::eval(['month_diff' => [['lit' => $jan], ['lit' => $apr]]], []) === -3, 'month_diff is signed');
    $assert(BiExpr::eval(['month_diff' => [['lit' => 0], ['lit' => $jan]]], []) === null, 'month_diff of an empty date is null');
    $assert(in_array('month_diff', BiDatasetCatalog::exprOps(), true), 'month_diff is advertised in the legend');
    $p = ReportParams::normalize(['year' => 2030, 'month' => 3, 'grain' => 'month']);
    $start = BiQueryBuilder::resolvePeriodValue(['period' => 'start'], $p, 'inclusive_dt');
    $assert($start === (int)mktime(0, 0, 0, 3, 1, 2030), 'period markers resolve (start of the selected month)');

    // --- validator ------------------------------------------------------------------------------------
    $base = static fn (array $priv, ?array $secs = null): array => [
        'v' => 1, 'id' => 'zz_priv', 'title' => 't', 'requires' => ['procedures'],
        'privacy' => $priv,
        'queries' => [['as' => 'q', 'from' => 'procedures', 'select' => [['agg' => 'count', 'as' => 'n']]]],
        'sections' => $secs ?? [['type' => 'table', 'title' => 't', 'from' => 'q', 'columns' => [['id' => 'n', 'label' => 'n']]]],
    ];
    $v = static fn (array $r): array => BiRecipeValidator::validate($r, 'zz_priv', false);
    $assert($v($base(['k_min' => 5, 'subject' => 'id_user', 'k_field' => 'clients']))['ok'] === true, 'validator accepts a valid privacy block');
    foreach ([
        'k_min below 2' => ['k_min' => 1, 'subject' => 'id_user', 'k_field' => 'clients'],
        'k_min not an integer' => ['k_min' => '5', 'subject' => 'id_user', 'k_field' => 'clients'],
        'no subject' => ['k_min' => 5, 'k_field' => 'clients'],
        'no k_field' => ['k_min' => 5, 'subject' => 'id_user'],
        'subject with a space' => ['k_min' => 5, 'subject' => 'id user', 'k_field' => 'clients'],
    ] as $why => $priv) {
        $assert($v($base($priv))['ok'] === false, "validator rejects privacy: {$why}");
    }
    $withPivot = $base(['k_min' => 5, 'subject' => 'id_user', 'k_field' => 'clients'], [['type' => 'pivot', 'title' => 'p']]);
    $assert($v($withPivot)['ok'] === false, 'validator rejects a pivot section under privacy (it reads the dataset directly)');

    // --- the guard (unit) -----------------------------------------------------------------------------
    $priv = ['k_min' => 5, 'subject' => 'id_user', 'k_field' => 'clients'];
    $secs = [['type' => 'table', 'from' => 'ok'], ['type' => 'metrics', 'items' => [['from' => 'tot', 'field' => 'clients']]]];
    $frames = [
        'ok' => [['g' => 'a', 'clients' => 9], ['g' => 'b', 'clients' => 4], ['g' => 'c', 'clients' => 5]],
        'tot' => [['clients' => 3]],
        'hidden' => [['id_user' => 7, 'clients' => 1]],
    ];
    $setFloor('0');
    $meta = BiRecipeEngine::applyPrivacy($priv, $frames, $secs);
    $assert(array_column($frames['ok'], 'g') === ['a', 'c'], 'rows below k are dropped, k itself is kept');
    $assert($frames['tot'] === [] && $meta['suppressed'] === ['ok' => 1, 'tot' => 1] && $meta['k_min'] === 5, 'a single-row KPI below k disappears; meta reports counts only');
    $assert(isset($frames['hidden'][0]['id_user']), 'a frame no section reads is not touched (and not exposed)');

    $throws = static function (callable $fn): string {
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return '';
    };
    $f2 = ['x' => [['id_user' => 7, 'clients' => 9]]];
    $assert(str_starts_with($throws(static function () use ($priv, &$f2): void {
        BiRecipeEngine::applyPrivacy($priv, $f2, [['type' => 'table', 'from' => 'x']]);
    }), 'privacy_subject_exposed:x.id_user'), 'a section frame with the subject column is refused');
    foreach (['phone', 'name', 'Email', 'client_id'] as $col) {
        $f3 = ['x' => [[$col => 'v', 'clients' => 9]]];
        $assert(str_starts_with($throws(static function () use ($priv, &$f3): void {
            BiRecipeEngine::applyPrivacy($priv, $f3, [['type' => 'table', 'from' => 'x']]);
        }), 'privacy_subject_exposed:'), "identifier-like column is refused: {$col}");
    }
    $f4 = ['x' => [['g' => 1, 'n' => 9]]];
    $assert(str_starts_with($throws(static function () use ($priv, &$f4): void {
        BiRecipeEngine::applyPrivacy($priv, $f4, [['type' => 'table', 'from' => 'x']]);
    }), 'privacy_k_field_missing:x'), 'a frame without the k column is refused (group size unknown)');
    $f5 = [];
    $assert($throws(static function () use (&$f5): void {
        BiRecipeEngine::applyPrivacy(['k_min' => 1, 'subject' => 's', 'k_field' => 'k'], $f5, []);
    }) === 'privacy_invalid', 'k < 2 is refused at run time too');
    $assert($throws(static function () use ($priv, &$f5): void {
        BiRecipeEngine::applyPrivacy($priv, $f5, [['type' => 'pivot']]);
    }) === 'privacy_pivot_unsupported', 'a pivot section is refused at run time');

    $setFloor('8');
    $f6 = ['ok' => [['clients' => 9], ['clients' => 7], ['clients' => 5]]];
    $m6 = BiRecipeEngine::applyPrivacy($priv, $f6, [['type' => 'table', 'from' => 'ok']]);
    $assert($m6['k_min'] === 8 && count($f6['ok']) === 1, 'instance floor [bi] k_min_floor raises k above the recipe value');
    $setFloor('3');
    $f7 = ['ok' => [['clients' => 9], ['clients' => 4], ['clients' => 5]]];
    $m7 = BiRecipeEngine::applyPrivacy($priv, $f7, [['type' => 'table', 'from' => 'ok']]);
    $assert($m7['k_min'] === 5 && count($f7['ok']) === 2, 'a floor below the recipe value cannot lower k');
    $setFloor('0');

    // --- shipped recipes ------------------------------------------------------------------------------
    $recipes = [];
    foreach (['client_retention_cohorts', 'client_ltv_repeat'] as $id) {
        $recipes[$id] = json_decode((string)file_get_contents($root . '/modules/procedures/recipes/bi/' . $id . '.json'), true);
        $assert(is_array($recipes[$id]) && ($recipes[$id]['privacy']['k_min'] ?? 0) >= 5, "shipped recipe {$id} declares privacy with k_min >= 5");
        $res = BiRecipeValidator::validate($recipes[$id], $id, false);
        $assert($res['ok'] === true, "shipped recipe {$id} validates");
    }

    // --- end to end on synthetic visits ----------------------------------------------------------------
    $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
    $pdo->exec("CREATE TABLE `{$table}` (ID INT AUTO_INCREMENT PRIMARY KEY, ID_USER INT NOT NULL, DTSTART INT NOT NULL,
        SUMM DECIMAL(12,2) NOT NULL, ENABLED INT NOT NULL DEFAULT 1, RESTORED INT NOT NULL DEFAULT 0) ENGINE=InnoDB");
    $ins = $pdo->prepare("INSERT INTO `{$table}` (ID_USER, DTSTART, SUMM) VALUES (?,?,?)");
    $visit = static function (int $uid, int $y, int $m, int $d, float $sum) use ($ins): void {
        $ins->execute([$uid, (int)mktime(10, 0, 0, $m, $d, $y), $sum]);
    };
    // Cohort Jan 2030: clients 910001..910006 (6 >= k). 910001-910003 come back in Feb, 910001 also in Mar.
    foreach (range(910001, 910006) as $u) {
        $visit($u, 2030, 1, 10, 1000);
    }
    foreach ([910001, 910002, 910003] as $u) {
        $visit($u, 2030, 2, 11, 500);
    }
    $visit(910001, 2030, 3, 12, 700);
    // Cohort Mar 2030: 3 clients (< k) — must never show up; one of them returns in Apr.
    foreach ([910011, 910012, 910013] as $u) {
        $visit($u, 2030, 3, 5, 2000);
    }
    $visit(910011, 2030, 4, 5, 300);
    // Not a cohort client: first visit in 2029, visits in 2030 (counts only for their own cohort).
    $visit(910021, 2029, 12, 20, 400);
    $visit(910021, 2030, 1, 20, 400);
    // Ignored rows: zero sum.
    $visit(910031, 2030, 1, 3, 0);

    EventBus::on('bi.datasets', static function ($payload) use ($table) {
        $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];
        $list[] = BiDatasetCatalog::define('zz_priv_visits', 'zz', $table, 'bi', [
            'period_field' => 'DTSTART',
            'period_kind' => 'inclusive_dt',
            'filters' => [],
            'fields' => [
                ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                ['id' => 'dtstart', 'col' => 'DTSTART', 'type' => 'datetime'],
                ['id' => 'summ', 'col' => 'SUMM', 'type' => 'float', 'agg' => true],
                ['id' => 'enabled', 'col' => 'ENABLED', 'type' => 'int'],
                ['id' => 'id_user', 'col' => 'ID_USER', 'type' => 'int'],
                ['id' => 'restored', 'col' => 'RESTORED', 'type' => 'int'],
            ],
            'joins' => [],
        ]);
        $payload['datasets'] = $list;

        return $payload;
    });
    BiDatasetCatalog::flush();
    $retarget = static function (array $r): array {
        $r['requires'] = ['zz_priv_visits'];
        foreach ($r['queries'] as &$q) {
            $q['from'] = 'zz_priv_visits';
        }
        unset($q);

        return $r;
    };
    $params = ReportParams::normalize(['year' => 2030, 'grain' => 'year']);
    $secRows = static function (array $report, string $type): array {
        foreach ($report['sections'] as $s) {
            if (($s['type'] ?? '') === $type) {
                return $s;
            }
        }

        return [];
    };

    $ltv = BiRecipeEngine::run($retarget($recipes['client_ltv_repeat']), $params);
    $json = (string)json_encode($ltv, JSON_UNESCAPED_UNICODE);
    $rows = $secRows($ltv, 'table')['rows'] ?? [];
    $assert(count($rows) === 1 && $rows[0]['clients'] === 6, 'LTV: only the 6-client cohort is shown; the 3-client cohort is suppressed');
    $assert((int)$rows[0]['revenue'] === 6000 + 1500 + 700, 'LTV: revenue of the cohort clients over their whole history (6000 + 1500 + 700)');
    $assert((int)$rows[0]['ltv'] === (int)round(8200 / 6) && abs($rows[0]['repeat_rate'] - 50.0) < 0.05, 'LTV and repeat rate (3 of 6 came back) are right');
    $assert(abs($rows[0]['visits_per_client'] - 1.7) < 0.05 && (int)$rows[0]['avg_check'] === (int)round(8200 / 10), 'visits per client and average check are right');
    $assert(($ltv['meta']['privacy']['suppressed']['by_cohort'] ?? 0) === 1 && ($ltv['meta']['privacy']['k_min'] ?? 0) === 5, 'meta reports how many groups were hidden, never who');

    $ret = BiRecipeEngine::run($retarget($recipes['client_retention_cohorts']), ReportParams::normalize(['year' => 2030, 'grain' => 'year']));
    $json .= (string)json_encode($ret, JSON_UNESCAPED_UNICODE);
    $rr = $secRows($ret, 'table')['rows'] ?? [];
    $byOffset = [];
    foreach ($rr as $row) {
        $byOffset[(int)$row['offset']] = $row;
    }
    $assert(isset($byOffset[0]) && $byOffset[0]['clients'] === 6 && $byOffset[0]['size'] === 6 && (float)$byOffset[0]['retention_pct'] === 100.0, 'retention: month 0 of the Jan cohort is 6 of 6 = 100%');
    $assert(!isset($byOffset[1]) && !isset($byOffset[2]), 'retention: cells with fewer than k clients (3 in Feb, 1 in Mar) are hidden');
    $assert(count($rr) === 1, 'retention: the 3-client Mar cohort contributes no row at all');

    $assert(!preg_match('/9100\d\d/', $json), 'scanner: no client id appears anywhere in the results');
    $assert(!str_contains($json, '"id_user"') && !str_contains($json, 'phone'), 'scanner: no identifier-like keys appear in the results');

    // The guard also stops a recipe that would leak: remove the k column from a frame a section reads.
    $leaky = $retarget($recipes['client_ltv_repeat']);
    $leaky['sections'][2]['from'] = 'cohort_clients';
    $msg = $throws(static function () use ($leaky, $params): void {
        BiRecipeEngine::run($leaky, $params);
    });
    $assert(str_starts_with($msg, 'privacy_subject_exposed:cohort_clients.'), 'a recipe that points a section at the per-client frame is refused, not run');

    $setFloor('7');
    $strict = BiRecipeEngine::run($retarget($recipes['client_ltv_repeat']), $params);
    $assert(($secRows($strict, 'table')['rows'] ?? []) === [] || ($secRows($strict, 'table')['rows'][0]['clients'] ?? 0) >= 7, 'instance floor 7 hides the 6-client cohort');
    $setFloor('0');

    // The opt-out twins (no privacy block) are a deliberate, separate pair of reports: same numbers, nothing hidden.
    foreach (['client_retention_cohorts', 'client_ltv_repeat'] as $id) {
        $full = json_decode((string)file_get_contents($root . '/modules/procedures/recipes/bi/' . $id . '_full.json'), true);
        $assert(is_array($full) && !isset($full['privacy']) && ($full['id'] ?? '') === $id . '_full', "{$id}_full has no privacy block");
        $assert(BiRecipeValidator::validate($full, $id . '_full', false)['ok'] === true, "{$id}_full validates");
        $recipes[$id . '_full'] = $full;
    }
    $ltvFull = BiRecipeEngine::run($retarget($recipes['client_ltv_repeat_full']), $params);
    $fullRows = $secRows($ltvFull, 'table')['rows'] ?? [];
    $assert(count($fullRows) === 2 && !isset($ltvFull['meta']['privacy']), 'LTV full: both cohorts (6 and 3 clients) are shown, no suppression meta');
    $retFull = BiRecipeEngine::run($retarget($recipes['client_retention_cohorts_full']), $params);
    $assert(count($secRows($retFull, 'table')['rows'] ?? []) > 1, 'retention full: small cells (Feb, Mar offsets) are shown');
    $assert(!str_contains((string)json_encode([$ltvFull, $retFull]), '"id_user"'), 'full variants still expose no id_user key');
} finally {
    Config::load($realCfg);
    try {
        $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
    } catch (Throwable $e) {
        // table may not exist if the run stopped early
    }
    foreach (glob($tmp . '/modules/*') ?: [] as $f) {
        @unlink($f);
    }
    @unlink($tmp . '/config.ini');
    @rmdir($tmp . '/modules');
    @rmdir($tmp);
}

echo $failed === 0 ? "\nAll sec-analytics checks passed\n" : "\n{$failed} check(s) FAILED\n";
exit($failed === 0 ? 0 : 1);
