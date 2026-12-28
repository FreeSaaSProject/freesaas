#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Budget core: article ↔ DPS type facts (unconfirmed moves excluded), plan lifecycle (past locked, future free),
 * pct/amount lines, break-even snapshot, plan/fact history and agent JSON, run in-process as a superadmin.
 * Creates throwaway fixtures and deletes them at the end.
 * Exit: 0 ok, 1 fail; SKIP if budget/ledger are off or no superadmin exists.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

if (!ModuleManager::isEnabled('budget') || !ModuleManager::isEnabled('ledger')
    || !class_exists('BudgetPlan', false) || !class_exists('LedgerMovesRepository', false)
    || !BudgetPlan::ready()
) {
    echo "SKIP budget/ledger disabled\n";
    exit(0);
}

$pdo = Database::pdo();
$uid = (int)$pdo->query(
    "SELECT u.id FROM base_users u JOIN base_admin_statuses s ON s.ID = u.ID_STATUS
     WHERE s.SUPERADMIN_ACCESS > 0 AND u.enabled = '1' ORDER BY u.id LIMIT 1"
)->fetchColumn();
if ($uid < 1) {
    echo "SKIP no enabled superadmin\n";
    exit(0);
}

/**
 * @param array<string,scalar> $pathArgs
 * @param array<string,scalar> $args
 * @return array{ok:bool,http:int,payload:?array,error:string}
 */
$call = static function (string $method, string $pattern, array $pathArgs = [], array $args = []): array {
    $resolved = Router::resolvePattern($pattern, $pathArgs);
    if ($resolved === null) {
        return ['ok' => false, 'http' => 404, 'payload' => null, 'error' => 'route not registered: ' . $pattern];
    }
    $route = $resolved['route'];
    $perm = $route['permission'] ?? null;
    if (is_string($perm) && $perm !== '' && !Auth::can($perm)) {
        return ['ok' => false, 'http' => 403, 'payload' => null, 'error' => 'missing permission ' . $perm];
    }
    $bag = [];
    foreach ($args as $k => $v) {
        $bag[(string)$k] = (string)$v;
    }
    $prev = [$_GET, $_POST, $_REQUEST, $_SERVER];
    $_GET = $bag + ['format' => 'json'];
    $_POST = $method === 'GET' ? [] : $bag + ['format' => 'json'];
    $_REQUEST = array_merge($_GET, $_POST);
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_ACCEPT'] = 'application/json';
    $res = AgentHttp::capture(static function () use ($route, $resolved): void {
        Router::invokeHandler($route['handler'], $resolved['params'], $route);
    });
    [$_GET, $_POST, $_REQUEST, $_SERVER] = $prev;
    return [
        'ok' => $res['ok'],
        'http' => (int)$res['http'],
        'payload' => $res['payload'],
        'error' => (string)$res['error'],
    ];
};

$factYm = '2020-03';
$futureYm = date('Y-m', strtotime('first day of +3 month'));
// article delete scenarios: a second future plan month and a past (locked) one
$delFutureYm = date('Y-m', strtotime('first day of +4 month'));
$delPastYm = '2019-05';
$created = ['moves' => [], 'types' => [], 'accounts' => [], 'articles' => []];
$cleaned = false;
/** Deletes everything the fixtures created; every step is isolated so one failure never leaves the rest behind. */
$cleanup = static function () use (&$created, &$cleaned, $pdo, $futureYm, $delFutureYm, $delPastYm): void {
    if ($cleaned) {
        return;
    }
    $cleaned = true;
    $step = static function (callable $fn): void {
        try {
            $fn();
        } catch (Throwable $e) {
            echo 'WARN cleanup: ' . $e->getMessage() . "\n";
        }
    };
    $in = static function (array $ids): string {
        return implode(',', array_fill(0, count($ids), '?'));
    };
    $types = array_values(array_unique(array_map('intval', $created['types'])));
    $accounts = array_values(array_unique(array_map('intval', $created['accounts'])));
    $step(static function () use ($pdo, &$created, $types, $in): void {
        $ids = array_map('intval', $created['articles']);
        if ($types !== []) {
            $st = $pdo->prepare('SELECT ID FROM base_budget_articles WHERE ID_TYPE IN (' . $in($types) . ')');
            $st->execute($types);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $ids[] = (int)$id;
            }
        }
        foreach (array_unique($ids) as $aid) {
            $pdo->prepare('DELETE FROM base_budget_plan_lines WHERE ID_ARTICLE = ?')->execute([$aid]);
            $pdo->prepare('DELETE FROM base_budget_articles WHERE ID = ?')->execute([$aid]);
        }
    });
    foreach ([$futureYm, $delFutureYm, $delPastYm] as $planYm) {
        $step(static function () use ($pdo, $planYm): void {
            $st = $pdo->prepare('SELECT ID FROM base_budget_plans WHERE PERIOD_YM = ?');
            $st->execute([$planYm]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $pid) {
                $pdo->prepare('DELETE FROM base_budget_plan_lines WHERE ID_PLAN = ?')->execute([$pid]);
                $pdo->prepare('DELETE FROM base_budget_plans WHERE ID = ?')->execute([$pid]);
            }
            $pdo->prepare('DELETE FROM base_budget_plan_revisions WHERE PERIOD_YM = ?')->execute([$planYm]);
        });
    }
    $step(static function () use ($pdo, &$created, $types, $accounts, $in): void {
        // by id, and by the fixture accounts / types in case a create call succeeded without reporting its id
        if ($created['moves'] !== []) {
            $ids = array_map('intval', $created['moves']);
            $pdo->prepare('DELETE FROM base_account_moves WHERE ID IN (' . $in($ids) . ')')->execute($ids);
        }
        if ($accounts !== []) {
            $pdo->prepare('DELETE FROM base_account_moves WHERE ID_ACCOUNT IN (' . $in($accounts) . ')')->execute($accounts);
        }
        if ($types !== []) {
            $pdo->prepare('DELETE FROM base_account_moves WHERE ID_TYPE IN (' . $in($types) . ')')->execute($types);
        }
    });
    $step(static function () use ($types): void {
        AccountMoveTypesRepository::deleteByIds($types);
    });
    $step(static function () use ($accounts): void {
        LedgerAccountsRepository::deleteByIds($accounts);
    });
};
// also covers a fatal error / exit inside the fixtures
register_shutdown_function($cleanup);

try {
    // Other modules may subscribe to budget.* hooks and change the rules (plan input mode, sheet layout, settings);
    // this check verifies the core only, so those listeners are muted for its duration.
    // a plain closure keeps &$created bound to the outer array (an arrow fn would copy it)
    $coreHooks = [
        'budget.agent.payload', 'budget.article.deleted', 'budget.article.fields', 'budget.article.saved',
        'budget.be.classify', 'budget.fact.links', 'budget.income.metrics', 'budget.income.saved',
        'budget.plan.flows', 'budget.plan.get', 'budget.plan.saved', 'budget.plan.saving', 'budget.revenue.base',
        'budget.settings.get', 'budget.settings.resolve', 'budget.settings.save', 'budget.settings.sections',
        'budget.sheet.blocks', 'budget.sheet.cells', 'budget.sheet.layout',
    ];
    EventBus::without($coreHooks, static function () use ($uid, $assert, $call, &$created, $factYm, $futureYm, $delFutureYm, $delPastYm, $pdo): void {
    Auth::runAs($uid, static function () use ($assert, $call, &$created, $factYm, $futureYm, $delFutureYm, $delPastYm, $pdo): void {
        $accountId = LedgerAccountsRepository::create(LedgerAccountsRepository::dataFromPost([
            'name' => 'zz budget chk', 'enabled' => 1,
        ]));
        $created['accounts'][] = $accountId;
        $folder = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz bud folder', 'direction' => 0, 'odds_type' => 1, 'enabled' => 1,
        ]));
        $created['types'][] = $folder;
        $mkType = static function (string $name, int $direction) use (&$created, $folder): int {
            $id = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
                'name' => $name, 'direction' => $direction, 'odds_type' => 1, 'enabled' => 1, 'pid' => $folder,
            ]));
            $created['types'][] = $id; // registered at once: cleanup removes it even if a later step fails
            return $id;
        };
        $revType = $mkType('zz bud income', 1);
        $costType = $mkType('zz bud cost', -1);
        $rentType = $mkType('zz bud rent', -1);
        // an operating expense type that no article is bound to
        $looseType = $mkType('zz bud loose', -1);

        // 1. Agent status + article CRUD
        $st = BudgetAgentOps::status();
        $assert(!empty($st['tables_ready']) && isset($st['issues']), 'agent status handler reports tables');
        $r = $call('POST', '/budget/articles/new', [], [
            'code' => 'ZZ_COST', 'name' => 'zz cost', 'kind' => 'opex', 'type_id' => $costType, 'behavior' => 'var',
        ]);
        $costArt = (int)($r['payload']['id'] ?? $r['payload']['article']['id'] ?? 0);
        $assert($r['ok'] && $costArt > 0, 'articles.save: variable article created');
        $created['articles'][] = $costArt;
        $r = $call('POST', '/budget/articles/new', [], [
            'code' => 'ZZ_RENT', 'name' => 'zz rent', 'kind' => 'opex', 'type_id' => $rentType, 'behavior' => 'fixed',
        ]);
        $rentArt = (int)($r['payload']['id'] ?? $r['payload']['article']['id'] ?? 0);
        $assert($r['ok'] && $rentArt > 0, 'articles.save: fixed article created');
        $created['articles'][] = $rentArt;
        $r = $call('POST', '/budget/articles/new', [], ['code' => '', 'name' => '']);
        $assert(!$r['ok'] && $r['http'] === 400, 'articles.save: empty code/name → 400');

        // 2. Facts: unconfirmed DPS never counts
        $dt = $factYm . '-10T12:00';
        $mk = static function (int $type, int $dir, string $sum, int $unconfirmed) use ($call, $accountId, $dt, &$created): void {
            $r = $call('POST', '/ledger/moves/new', [], [
                'account_id' => $accountId, 'type_id' => $type, 'direction' => $dir, 'summ' => $sum,
                'descr' => 'zz bud chk', 'dt' => $dt, 'unconfirmed' => $unconfirmed,
            ]);
            if (!empty($r['payload']['id'])) {
                $created['moves'][] = (int)$r['payload']['id'];
            }
        };
        $mk($revType, 1, '100000', 0);
        $mk($costType, -1, '10000', 0);
        $mk($costType, -1, '5000', 1);
        $mk($rentType, -1, '20000', 0);
        $assert(count($created['moves']) === 4, 'fixtures: 4 DPS created (' . count($created['moves']) . ')');
        BudgetFact::flushCache();
        $from = (int)strtotime($factYm . '-01 00:00:00');
        $to = (int)strtotime('+1 month', $from);
        $spend = BudgetFact::spendByType($from, $to, BudgetBranch::ALL);
        $assert(abs((float)($spend[$costType] ?? 0) - 10000.0) < 0.01, 'fact: unconfirmed move excluded from article spend');
        $assert(abs(BudgetFact::sumByTypes([$revType], 1, $from, $to, BudgetBranch::ALL) - 100000.0) < 0.01, 'fact: revenue by type');
        $by = BudgetFact::byArticle(BudgetArticlesRepository::listAll(true), $from, $to, BudgetBranch::ALL);
        $assert(abs((float)($by[$rentArt] ?? 0) - 20000.0) < 0.01, 'fact: byArticle for fixed article');

        // 2b. Unallocated expenses: operating expense types no enabled article covers
        $mk($looseType, -1, '7000', 0);
        $mk($looseType, -1, '3000', 1); // unconfirmed: never counts
        $assert(count($created['moves']) === 6, 'fixtures: unallocated DPS created (' . count($created['moves']) . ')');
        BudgetFact::flushCache();
        $byLoose = BudgetFact::unallocatedByType($from, $to, BudgetBranch::ALL);
        $assert(abs((float)($byLoose[$looseType] ?? 0) - 7000.0) < 0.01, 'unallocated: unbound type counts, unconfirmed excluded');
        $assert(!isset($byLoose[$costType]) && !isset($byLoose[$rentType]), 'unallocated: types bound to articles are excluded');
        $assert(!isset($byLoose[$revType]), 'unallocated: income types are not expenses');
        $assert(abs(BudgetFact::unallocated($from, $to, BudgetBranch::ALL) - array_sum($byLoose)) < 0.01, 'unallocated: total = Σ per type');
        $assert(abs(BudgetFact::unallocated(1, 2, BudgetBranch::ALL)) < 0.01, 'unallocated: empty period is 0');
        // the sheet is read for «all branches»: the fixture account may belong to a branch when branches are on
        $sheet = BudgetHistory::month($factYm, BudgetBranch::ALL);
        $sheetRows = [];
        foreach ($sheet['sheet'] as $sr) {
            $sheetRows[(string)$sr['key']] = $sr;
        }
        $spanFrom = (int)strtotime((string)$sheet['periods'][0]['span_from'] . ' 00:00:00');
        $spanTo = (int)strtotime((string)$sheet['periods'][0]['span_to'] . ' 00:00:00 +1 day');
        $uFact = (float)($sheetRows['unallocated']['cells'][0]['fact'] ?? -1);
        $assert(isset($sheetRows['unallocated']) && abs($uFact - BudgetFact::unallocated($spanFrom, $spanTo, BudgetBranch::ALL)) < 0.01 && $uFact >= 7000.0 - 0.01, 'sheet: unallocated row shown with its fact');
        $cellFact = static function (string $key) use ($sheetRows): float {
            return (float)($sheetRows[$key]['cells'][0]['fact'] ?? 0.0);
        };
        $revFact = $cellFact('revenue');
        $margin = $revFact - $cellFact('variable_total');
        $assert(abs($cellFact('margin') - $margin) < 0.01, 'sheet: margin = revenue − variable');
        $assert(abs($cellFact('operating') - ($margin - $cellFact('fixed_total') - $uFact)) < 0.01, 'sheet: operating = margin − fixed − unallocated');
        $assert(abs($cellFact('net') - ($cellFact('operating') - $cellFact('below_total'))) < 0.01, 'sheet: net = operating − below');
        $ms = BudgetSheet::monthSheet($factYm, BudgetBranch::ALL);
        $uJson = null;
        foreach ($ms['rows'] as $mr) {
            if (($mr['row_kind'] ?? '') === 'unallocated') {
                $uJson = $mr;
            }
        }
        $assert($uJson !== null && abs((float)$uJson['fact_amount'] - $uFact) < 0.01 && abs((float)$ms['unallocated'] - $uFact) < 0.01, 'json: monthSheet carries the unallocated row and total');
        $ws = BudgetSheet::weekSheet($factYm, BudgetBranch::ALL);
        $assert((float)$ws['unallocated'] >= 7000.0 - 0.01, 'json: weekSheet unallocated total');
        $yr = BudgetHistory::year(2020, BudgetBranch::ALL);
        $assert((float)$yr['totals']['unallocated'] >= 7000.0 - 0.01, 'history: totals.unallocated');
        $st = BudgetAgentOps::status();
        $assert(isset($st['unallocated']['types_n'], $st['unallocated']['sum']), 'agent status exposes unallocated');
        $recent = (int)strtotime('first day of this month 00:00:00');
        $mkRecent = $call('POST', '/ledger/moves/new', [], [
            'account_id' => $created['accounts'][0], 'type_id' => $looseType, 'direction' => -1, 'summ' => '1234',
            'descr' => 'zz bud chk', 'dt' => date('Y-m-d', $recent) . 'T00:01',
        ]);
        if (!empty($mkRecent['payload']['id'])) {
            $created['moves'][] = (int)$mkRecent['payload']['id'];
        }
        BudgetFact::flushCache();
        $st = BudgetAgentOps::status();
        $codes = array_column((array)$st['issues'], 'code');
        $assert(in_array('budget_unallocated_spend', $codes, true) && (float)$st['unallocated']['sum'] >= 1234.0 - 0.01 && (int)$st['unallocated']['types_n'] >= 1, 'agent status: budget_unallocated_spend issue with sum');
        // the setting «off» (forced here through settings.resolve, not persisted) hides the row and stops subtracting it
        EventBus::on('budget.settings.resolve', static function (array $p): array {
            if (($p['key'] ?? '') === 'unallocated_row') {
                $p['value'] = 'off';
            }
            return $p;
        });
        BudgetFact::flushCache();
        $off = BudgetHistory::month($factYm, BudgetBranch::ALL);
        $offRows = [];
        foreach ($off['sheet'] as $sr) {
            $offRows[(string)$sr['key']] = $sr;
        }
        $assert(!isset($offRows['unallocated']), 'setting off: row hidden');
        $assert(abs((float)($offRows['operating']['cells'][0]['fact'] ?? 0) - (($revFact - $cellFact('variable_total')) - $cellFact('fixed_total'))) < 0.01, 'setting off: operating ignores unallocated');

        // 2d. Month basis: calendar months (default) vs whole weeks by Thursday (forced through settings.resolve)
        $assert(BudgetSettings::defaults()['month_basis'] === 'calendar', 'month_basis: default is calendar');
        $basisForce = null;
        EventBus::on('budget.settings.resolve', static function (array $p) use (&$basisForce): array {
            if (($p['key'] ?? '') === 'month_basis' && $basisForce !== null) {
                $p['value'] = $basisForce;
            }
            return $p;
        });
        // 2020-03-31 is a Tuesday: its week (30.03–05.04) has its Thursday in April
        $r = $call('POST', '/ledger/moves/new', [], [
            'account_id' => $accountId, 'type_id' => $costType, 'direction' => -1, 'summ' => '777',
            'descr' => 'zz bud chk', 'dt' => '2020-03-31T12:00',
        ]);
        if (!empty($r['payload']['id'])) {
            $created['moves'][] = (int)$r['payload']['id'];
        }
        $assert(!empty($r['payload']['id']), 'month_basis: month-end DPS created');
        BudgetFact::flushCache();
        $articlesAll = BudgetArticlesRepository::listAll(true);
        $spanFact = static function (string $ym, string $basis) use ($articlesAll, $costArt): float {
            $s = BudgetPeriods::monthSpan($ym, $basis);
            return $s === null ? -1.0 : (float)(BudgetFact::byArticle($articlesAll, $s['from'], $s['end'], BudgetBranch::ALL)[$costArt] ?? 0.0);
        };
        $assert(abs($spanFact('2020-03', 'calendar') - 10777.0) < 0.01, 'calendar: month-end DPS counts in 2020-03');
        $assert(abs($spanFact('2020-04', 'calendar')) < 0.01, 'calendar: month-end DPS not in 2020-04');
        $assert(abs($spanFact('2020-03', 'weeks') - 10000.0) < 0.01, 'weeks: month-end DPS left out of 2020-03');
        $assert(abs($spanFact('2020-04', 'weeks') - 777.0) < 0.01, 'weeks: month-end DPS counts in 2020-04');
        $costKey = 'variable:ZZ_COST';
        $histFact = static function (string $ym) use ($costKey): array {
            $out = ['month' => -1.0, 'weeks' => [], 'week_sum' => 0.0];
            foreach (BudgetHistory::month($ym, BudgetBranch::ALL)['sheet'] as $sr) {
                if ((string)$sr['key'] === $costKey) {
                    $out['month'] = (float)($sr['cells'][0]['fact'] ?? 0.0);
                }
            }
            $wk = BudgetHistory::weeks($ym, BudgetBranch::ALL);
            foreach ($wk['sheet'] as $sr) {
                if ((string)$sr['key'] !== $costKey) {
                    continue;
                }
                foreach ($sr['cells'] as $i => $c) {
                    $k = (string)$wk['columns'][$i]['key'] . ' ' . (string)$wk['columns'][$i]['from'] . '..' . (string)$wk['columns'][$i]['to'];
                    $out['weeks'][$k] = (float)($c['fact'] ?? 0.0);
                    $out['week_sum'] += (float)($c['fact'] ?? 0.0);
                }
            }
            return $out;
        };
        $basisForce = 'calendar';
        $mar = $histFact('2020-03');
        $apr = $histFact('2020-04');
        $assert(abs($mar['month'] - 10777.0) < 0.01 && abs($apr['month']) < 0.01, 'calendar: history month facts 2020-03 / 2020-04');
        $assert(abs((float)($mar['weeks']['2020-03-30 2020-03-30..2020-03-31'] ?? -1) - 777.0) < 0.01, 'calendar: border week clipped to 30–31.03 carries the DPS');
        $assert(abs((float)($apr['weeks']['2020-03-30 2020-04-01..2020-04-05'] ?? -1)) < 0.01, 'calendar: same week in April (01–05.04) does not count it again');
        $assert(abs($mar['week_sum'] - $mar['month']) < 0.01 && abs($apr['week_sum'] - $apr['month']) < 0.01, 'calendar: Σ week facts = month fact');
        $basisForce = 'weeks';
        $marW = $histFact('2020-03');
        $aprW = $histFact('2020-04');
        $assert(abs($marW['month'] - 10000.0) < 0.01 && abs($aprW['month'] - 777.0) < 0.01, 'weeks: history month facts 2020-03 / 2020-04');
        $assert(abs($marW['week_sum'] - $marW['month']) < 0.01 && abs($aprW['week_sum'] - $aprW['month']) < 0.01, 'weeks: Σ week facts = month fact');
        $basisForce = null;

        $cal = BudgetPeriods::weeksInMonth('2026-03', 'calendar');
        $calDays = array_sum(array_column($cal, 'days'));
        $first = $cal[0] ?? [];
        $last = $cal[count($cal) - 1] ?? [];
        $assert(count($cal) === 6 && $calDays === 31, 'calendar: weeksInMonth(2026-03) = 6 weeks, Σ days = 31');
        $assert((string)($first['week_start'] ?? '') === '2026-02-23' && (int)($first['days'] ?? 0) === 1
            && date('Y-m-d', (int)($first['from'] ?? 0)) === '2026-03-01', 'calendar: first week clipped to 01.03');
        $assert((string)($last['week_start'] ?? '') === '2026-03-30' && (int)($last['days'] ?? 0) === 2
            && date('Y-m-d', (int)($last['to'] ?? 0)) === '2026-03-31' && date('Y-m-d', (int)($last['end'] ?? 0)) === '2026-04-01', 'calendar: last week clipped to 31.03');
        $span = BudgetPeriods::monthSpan('2026-03', 'calendar');
        $assert($span !== null && date('Y-m-d H:i', $span['from']) === '2026-03-01 00:00' && date('Y-m-d H:i', $span['to']) === '2026-03-31 00:00'
            && date('Y-m-d H:i', $span['end']) === '2026-04-01 00:00', 'calendar: monthSpan(2026-03) = 01.03 .. 31.03, end 01.04');
        $wk = BudgetPeriods::weeksInMonth('2027-03', 'weeks');
        $assert(array_column($wk, 'week_start') === ['2027-03-01', '2027-03-08', '2027-03-15', '2027-03-22']
            && array_column($wk, 'days') === [7, 7, 7, 7], 'weeks: weeksInMonth(2027-03) = the old 4 weeks');
        $span = BudgetPeriods::monthSpan('2027-03', 'weeks');
        $assert($span !== null && date('Y-m-d', $span['from']) === '2027-03-01' && date('Y-m-d', $span['to']) === '2027-03-28'
            && $span['end'] === (int)strtotime('2027-03-29 00:00:00'), 'weeks: monthSpan(2027-03) = Monday 01.03 .. Sunday 28.03');
        $wk = BudgetPeriods::weeksInMonth('2026-03', 'weeks');
        $assert(array_column($wk, 'week_start') === ['2026-03-02', '2026-03-09', '2026-03-16', '2026-03-23'], 'weeks: weeksInMonth(2026-03) keeps the Thursday rule');

        // 2c. Branch notice helpers
        $assert(BudgetBranch::hasAccounts(0) && BudgetBranch::hasAccounts(BudgetBranch::ALL), 'branch: network / all always have accounts');
        $assert(!BudgetBranch::hasAccounts(987654321), 'branch: hasAccounts false for a branch id without accounts');
        $assert(BudgetBranch::isActive() || BudgetBranch::notices(987654321) === [], 'branch: no notice while branches are inactive');
        $r = $call('GET', '/budget', [], ['ym' => $factYm]);
        $assert($r['ok'] && is_array($r['payload']['notices'] ?? null), 'sheet json has notices[]');
        $r = $call('GET', '/budget/history', [], ['year' => 2020]);
        $assert($r['ok'] && is_array($r['payload']['notices'] ?? null), 'history json has notices[]');

        // 3. Plan lifecycle
        $g = BudgetPlan::guard($factYm);
        $assert(!empty($g['locked']), 'guard: past month is locked');
        try {
            BudgetPlan::save($factYm, [$costArt => ['mode' => 'pct', 'pct' => 10]], ['target_revenue' => 100000]);
            $assert(false, 'save: past month must be refused');
        } catch (Throwable $e) {
            $assert(true, 'save: past month refused');
        }
        $g = BudgetPlan::guard($futureYm);
        $assert(empty($g['locked']), 'guard: future month is free');
        $lines = [
            $costArt => ['mode' => 'pct', 'pct' => 30, 'amount' => 0],
            $rentArt => ['mode' => 'amount', 'pct' => 0, 'amount' => 20000],
        ];
        BudgetPlan::save($futureYm, $lines, ['target_revenue' => 200000, 'variant' => 'base', 'context' => 'agent']);
        $plan = BudgetPlan::find($futureYm, 0);
        $assert($plan !== null && (float)($plan['target_revenue'] ?? 0) === 200000.0, 'plan: saved with target revenue');
        $pl = (array)($plan['lines'] ?? []);
        $assert((string)($pl[$costArt]['mode'] ?? '') === 'pct' && abs((float)($pl[$costArt]['pct'] ?? 0) - 30.0) < 0.001, 'plan: pct line stored');
        $assert((string)($pl[$rentArt]['mode'] ?? '') === 'amount' && abs((float)($pl[$rentArt]['amount'] ?? 0) - 20000.0) < 0.01, 'plan: amount line stored');
        $lines[$costArt]['pct'] = 35;
        BudgetPlan::save($futureYm, $lines, ['target_revenue' => 200000, 'context' => 'agent']);
        $assert(count(BudgetPlan::revisions($futureYm, 0)) >= 1, 'plan: revision kept after change');
        try {
            BudgetPlan::save($futureYm, [$costArt => ['mode' => 'pct', 'pct' => 150]], ['target_revenue' => 200000]);
            $assert(false, 'save: pct > 100 must be refused');
        } catch (Throwable $e) {
            $assert(true, 'save: pct > 100 refused');
        }

        // 4. Break-even + agent JSON
        $be = BudgetBreakEven::snapshot($futureYm, 0);
        $assert(isset($be['be_revenue']) && (float)$be['be_revenue'] > 0, 'be: break-even revenue computed');
        // fixed 20000 / (1 - 35%) ≈ 30769
        $assert(abs((float)$be['be_revenue'] - 20000 / 0.65) < 5, 'be: fixed ÷ (1 − variable share)');
        $r = $call('GET', '/budget/plan/edit', [], ['ym' => $futureYm]);
        $assert($r['ok'] && !empty($r['payload']), 'plan.get json ok');
        $r = $call('GET', '/budget/history', [], ['year' => 2020]);
        $assert($r['ok'] && !empty($r['payload']), 'history json ok');
        $r = $call('GET', '/budget/be', [], ['ym' => $futureYm]);
        $assert($r['ok'], 'be json ok');
        $r = $call('GET', '/budget/analytics');
        $assert($r['ok'], 'analytics json ok');
        $r = $call('GET', '/budget/settings');
        $assert($r['ok'] && !empty($r['payload']), 'settings.get json ok');
        $r = $call('GET', '/budget');
        $assert($r['ok'], 'sheet json ok');

        // 5. Ledger badge hook
        $payload = EventBus::emit('ledger.moves.badges', ['moves' => [], 'badges' => []]);
        $assert(is_array($payload), 'ledger.moves.badges listener keeps payload');

        // 6. Article delete: unused / future lines / past locked lines / event veto / blockers / routes
        $mkArticle = static function (string $code) use ($call, &$created): int {
            $r = $call('POST', '/budget/articles/new', [], ['code' => $code, 'name' => 'zz del ' . $code, 'kind' => 'opex', 'behavior' => 'var', 'enabled' => 1]);
            $id = (int)($r['payload']['id'] ?? 0);
            if ($id > 0) {
                $created['articles'][] = $id; // registered at once: cleanup removes it even when a later step fails
            }
            return $id;
        };
        $lineCount = static function (int $aid) use ($pdo): int {
            $st = $pdo->prepare('SELECT COUNT(*) FROM base_budget_plan_lines WHERE ID_ARTICLE = ?');
            $st->execute([$aid]);
            return (int)$st->fetchColumn();
        };
        $deleted = [];
        $veto = '';
        $blockId = 0;
        EventBus::on('budget.article.deleted', static function ($p) use (&$deleted, &$veto) {
            if (is_array($p)) {
                $deleted[] = $p;
                if ($veto !== '') {
                    $p['error'] = $veto;
                }
            }
            return $p;
        });
        EventBus::on('core.bulk.check_item', static function ($p) use (&$blockId) {
            if (is_array($p) && ($p['list_id'] ?? '') === 'budget_articles' && $blockId > 0 && (int)($p['id'] ?? 0) === $blockId) {
                $p['blocked'] = true;
                $p['reason'] = 'zz blocked by a subscriber';
            }
            return $p;
        });
        $threw = static function (callable $fn): string {
            try {
                $fn();
            } catch (Throwable $e) {
                return $e->getMessage();
            }
            return '';
        };

        $assert(BulkActions::actionDef('budget_articles', 'delete') !== null, 'article delete: bulk action registered (permission budget.edit)');
        $assert($threw(static fn() => BudgetArticlesRepository::delete(999999999)) === t('budget.articles.err.not_found'), 'article delete: unknown id refused');
        $assert($threw(static fn() => BudgetArticlesRepository::delete(0)) !== '', 'article delete: id 0 refused');

        // unused article
        $unusedArt = $mkArticle('ZZDEL1');
        $assert($unusedArt > 0, 'article delete: fixture article created');
        $u = BudgetArticlesRepository::usage($unusedArt);
        $assert($u['lines'] === 0 && $u['months'] === 0 && $u['locked_lines'] === 0, 'article delete: unused article has no usage');
        $deleted = [];
        $res = BudgetArticlesRepository::delete($unusedArt, ['context' => 'agent']);
        $assert((int)$res['article']['id'] === $unusedArt && BudgetArticlesRepository::find($unusedArt) === null, 'article delete: unused article deleted');
        $assert(count($deleted) === 1 && (string)$deleted[0]['context'] === 'agent' && (int)$deleted[0]['article']['id'] === $unusedArt && isset($deleted[0]['usage']['lines']), 'article delete: budget.article.deleted carries article, usage, context');

        // article with future plan lines: deleted together with its lines, other lines untouched
        $futArt = $mkArticle('ZZDEL2');
        $keepArt = $mkArticle('ZZDEL3');
        BudgetPlan::save($delFutureYm, [
            $futArt => ['mode' => 'pct', 'pct' => 10],
            $keepArt => ['mode' => 'pct', 'pct' => 20],
        ], ['target_revenue' => 100000, 'context' => 'agent']);
        BudgetPlan::save($delFutureYm, [
            $futArt => ['mode' => 'pct', 'pct' => 12],
            $keepArt => ['mode' => 'pct', 'pct' => 20],
        ], ['target_revenue' => 100000, 'context' => 'agent']);
        $u = BudgetArticlesRepository::usage($futArt);
        $assert($u['lines'] === 1 && $u['months'] === 1 && $u['months_list'] === [$delFutureYm] && $u['locked_lines'] === 0, 'article delete: usage counts plan lines and months');
        $assert(BudgetArticlesRepository::deleteBlockReason($futArt) === '' && BulkActions::checkItem('budget_articles', 'delete', $futArt) === '', 'article delete: future lines do not block');
        $revBefore = count(BudgetPlan::revisions($delFutureYm, 0));
        $deleted = [];
        $res = BudgetArticlesRepository::tryDelete($futArt, ['context' => 'ui']);
        $assert(!empty($res['ok']) && $res['usage']['lines'] === 1 && BudgetArticlesRepository::find($futArt) === null && $lineCount($futArt) === 0, 'article delete: article with future lines deleted, its lines gone');
        $assert($lineCount($keepArt) === 1 && abs((float)(BudgetPlan::find($delFutureYm, 0)['lines'][$keepArt]['pct'] ?? 0) - 20.0) < 0.001, 'article delete: other articles keep their plan lines');
        $assert(count(BudgetPlan::revisions($delFutureYm, 0)) === $revBefore && $revBefore >= 1, 'article delete: plan revisions are kept (history)');
        $assert(count($deleted) === 1 && (string)$deleted[0]['context'] === 'ui' && (int)$deleted[0]['usage']['lines'] === 1, 'article delete: event usage matches');

        // article with a line in a past (locked) month: refused, «disable» is the alternative
        $pastArt = $mkArticle('ZZDEL4');
        $pdo->prepare('INSERT INTO base_budget_plans (PERIOD_YM, ID_BRANCH, VARIANT, TARGET_REVENUE, NOTE, DT_UPDATE) VALUES (?,?,?,?,?,?)')
            ->execute([$delPastYm, 0, '', 50000, 'zz del past', time()]);
        $pastPlanId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO base_budget_plan_lines (ID_PLAN, ID_ARTICLE, MODE, PCT, AMOUNT) VALUES (?,?,?,?,?)')
            ->execute([$pastPlanId, $pastArt, 'pct', 10, 5000]);
        $assert(BudgetPlan::state($delPastYm, null, 0) === BudgetPlan::STATE_PAST, 'article delete: fixture month is locked (past)');
        $u = BudgetArticlesRepository::usage($pastArt);
        $assert($u['lines'] === 1 && $u['locked_lines'] === 1 && $u['locked_months'] === [$delPastYm], 'article delete: usage reports the locked month');
        $deleted = [];
        $msg = $threw(static fn() => BudgetArticlesRepository::delete($pastArt));
        $assert($msg !== '' && strpos($msg, $delPastYm) !== false && $msg === BudgetArticlesRepository::deleteBlockReason($pastArt), 'article delete: past locked line → refused with the in_history error');
        $assert(BudgetArticlesRepository::find($pastArt) !== null && $lineCount($pastArt) === 1 && $deleted === [], 'article delete: refused delete changes nothing, no event');
        $assert(BulkActions::checkItem('budget_articles', 'delete', $pastArt) === $msg, 'article delete: core.bulk.check_item blocks with the same reason');
        $res = BudgetArticlesRepository::tryDelete($pastArt);
        $assert(empty($res['ok']) && (int)$res['http'] === 409 && ($res['alternative'] ?? '') === 'disable' && (int)$res['usage']['locked_lines'] === 1, 'article delete: tryDelete → 409 + alternative=disable');
        BudgetArticlesRepository::save($pastArt, ['code' => 'ZZDEL4', 'name' => 'zz del ZZDEL4', 'kind' => 'opex', 'enabled' => 0]);
        $assert((int)(BudgetArticlesRepository::find($pastArt)['enabled'] ?? 1) === 0, 'article delete: «disable» keeps the article and its history');

        // a subscriber vetoes through the event payload: nothing is deleted
        $vetoArt = $mkArticle('ZZDEL5');
        BudgetPlan::save($delFutureYm, [
            $keepArt => ['mode' => 'pct', 'pct' => 20],
            $vetoArt => ['mode' => 'pct', 'pct' => 5],
        ], ['target_revenue' => 100000, 'context' => 'agent']);
        $veto = 'zz veto';
        $deleted = [];
        $msg = $threw(static fn() => BudgetArticlesRepository::delete($vetoArt));
        $assert($msg === 'zz veto' && count($deleted) === 1, 'article delete: budget.article.deleted error vetoes');
        $assert(BudgetArticlesRepository::find($vetoArt) !== null && $lineCount($vetoArt) === 1, 'article delete: veto rolls the deletion back (article and lines stay)');
        $veto = '';
        // a core.bulk.check_item subscriber blocks as well
        $blockId = $vetoArt;
        $res = BudgetArticlesRepository::tryDelete($vetoArt);
        $assert(empty($res['ok']) && (int)$res['http'] === 409 && $res['error'] === 'zz blocked by a subscriber' && BudgetArticlesRepository::find($vetoArt) !== null, 'article delete: core.bulk.check_item blocker refuses');
        $blockId = 0;

        // routes: session JSON route + token op honor the platform flag app.agent_allow_delete (memory-only switch here)
        $flag = new ReflectionProperty(Config::class, 'data');
        $flag->setAccessible(true);
        $cfgData = $flag->getValue();
        $hadFlag = $cfgData['app']['agent_allow_delete'] ?? null;
        $setFlag = static function (?string $v) use ($flag): void {
            $d = $flag->getValue();
            if ($v === null) {
                unset($d['app']['agent_allow_delete']);
            } else {
                $d['app']['agent_allow_delete'] = $v;
            }
            $flag->setValue(null, $d);
        };
        $routeArt = $mkArticle('ZZDEL6');
        $tokenArt = $mkArticle('ZZDEL7');
        try {
            $setFlag('0');
            $r = $call('POST', '/budget/articles/{id}/delete', ['id' => $routeArt]);
            $assert(!$r['ok'] && $r['http'] === 403 && BudgetArticlesRepository::find($routeArt) !== null, 'article delete route: JSON refused while agent delete is off');
            $op = BudgetAgentOps::articlesDelete();
            $assert(empty($op['ok']) && (int)$op['http'] === 403, 'article delete token op: refused while agent delete is off');
            $setFlag('1');
            $r = $call('POST', '/budget/articles/{id}/delete', ['id' => $pastArt]);
            $assert(!$r['ok'] && $r['http'] === 409 && ($r['payload']['alternative'] ?? '') === 'disable', 'article delete route: locked article → 409 alternative=disable');
            $r = $call('POST', '/budget/articles/{id}/delete', ['id' => 999999999]);
            $assert(!$r['ok'] && $r['http'] === 404, 'article delete route: unknown id → 404');
            $r = $call('POST', '/budget/articles/{id}/delete', ['id' => $routeArt]);
            $assert($r['ok'] && (int)($r['payload']['article']['id'] ?? 0) === $routeArt && BudgetArticlesRepository::find($routeArt) === null, 'article delete route: deleted, payload carries article + usage');
            $prev = [$_POST, $_REQUEST];
            $_POST = ['id' => (string)$tokenArt];
            $_REQUEST = $_POST;
            $op = BudgetAgentOps::articlesDelete();
            [$_POST, $_REQUEST] = $prev;
            $assert(!empty($op['ok']) && BudgetArticlesRepository::find($tokenArt) === null && isset($op['usage']['lines']), 'article delete token op: deleted');
        } finally {
            $setFlag($hadFlag === null ? null : (string)$hadFlag);
        }
    });
    });
} catch (Throwable $e) {
    $assert(false, 'exception: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
}
$cleanup();
echo $failed === 0 ? "check-budget: OK\n" : "check-budget: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
