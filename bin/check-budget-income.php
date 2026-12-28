#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Budget income planning: month plan with a specialist × service line (derived totals) and plain metrics in a
 * future month, week redistribution, branch isolation, `budget.income.saved` payload, purgeMonth, fact collectors
 * (floats with modules off, unconfirmed DPS excluded from income_cash). Throwaway fixtures, removed at the end.
 * Exit: 0 ok, 1 fail; SKIP if budget/ledger are off, tables are missing or no superadmin exists.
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
) {
    echo "SKIP budget/ledger disabled\n";
    exit(0);
}
foreach (['BudgetIncomeMetrics', 'BudgetIncomeFacts', 'BudgetIncomePlansRepository', 'BudgetIncomeAutofill', 'BudgetIncomeLink', 'BudgetIncomeAgent'] as $cls) {
    if (!class_exists($cls, false)) {
        require_once base_path('modules/budget/lib/' . $cls . '.php');
    }
}
if (!BudgetIncomePlansRepository::ready()) {
    echo "SKIP budget income tables missing (migrate run --module=budget)\n";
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
 * @param array<string,scalar> $args
 * @return array{ok:bool,http:int,payload:?array,error:string}
 */
$call = static function (string $method, string $pattern, array $args = []): array {
    $resolved = Router::resolvePattern($pattern, []);
    if ($resolved === null) {
        return ['ok' => false, 'http' => 404, 'payload' => null, 'error' => 'route not registered: ' . $pattern];
    }
    $route = $resolved['route'];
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
    return ['ok' => $res['ok'], 'http' => (int)$res['http'], 'payload' => $res['payload'], 'error' => (string)$res['error']];
};

$ym = date('Y-m', (int)strtotime('first day of +30 month'));
$factYm = '2019-05';
$staffId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM base_users')->fetchColumn() + 7001;
$goodId = (Database::tableExists('base_products') ? (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM base_products')->fetchColumn() : 0) + 7001;
$fakeBranch = (Database::tableExists('base_branches') ? (int)$pdo->query('SELECT COALESCE(MAX(ID), 0) FROM base_branches')->fetchColumn() : 0) + 7001;
$sg = 'sg:' . $staffId . ':' . $goodId;

$listen = ['on' => false, 'saved' => [], 'basis' => null, 'off' => null, 'staff' => null, 'goods' => null, 'runs' => []];
// border-week scenario months (calendar basis: the week 28.07–03.08 of 2031 is shared by both)
$bwJul = '2031-07';
$bwAug = '2031-08';
// metric-configuration scenario month (settings are forced through budget.settings.resolve, never written)
$cfgYm = date('Y-m', (int)strtotime('first day of +31 month'));
// counting wrappers around collectors + a probe metric of this script (proves that off metrics are never collected)
EventBus::on('budget.income.metrics', static function ($p) use (&$listen) {
    if (!$listen['on'] || !is_array($p)) {
        return $p;
    }
    $count = static function (string $id, callable $orig) use (&$listen): callable {
        return static function (array $ctx) use ($id, $orig, &$listen) {
            $listen['runs'][$id] = ($listen['runs'][$id] ?? 0) + 1;
            return call_user_func($orig, $ctx);
        };
    };
    foreach ($p['metrics'] ?? [] as $i => $m) {
        $id = (string)($m['id'] ?? '');
        if (in_array($id, ['clients_new', 'clients_rebook', 'clients_repeat', 'sg:*', 'staff:*', 'good:*'], true) && is_callable($m['collector'] ?? null)) {
            $p['metrics'][$i]['collector'] = $count($id, $m['collector']);
        }
    }
    $p['metrics'][] = [
        'id' => 'zz_probe',
        'label_key' => 'budget.income.metric.leads',
        'kind' => 'count',
        'has_count' => true,
        'has_amount' => false,
        'module' => 'budget',
        'collector' => $count('zz_probe', static fn(array $ctx): array => ['available' => true, 'amount' => 0.0, 'count' => 7.0]),
    ];
    return $p;
});
EventBus::on('budget.income.saved', static function ($p) use (&$listen) {
    if ($listen['on'] && is_array($p)) {
        $listen['saved'][] = $p;
    }
    return $p;
});
EventBus::on('budget.settings.resolve', static function ($p) use (&$listen) {
    if ($listen['on'] && is_array($p) && ($p['key'] ?? '') === 'revenue_source') {
        $p['value'] = 'operating';
    }
    if ($listen['on'] && is_array($p) && ($p['key'] ?? '') === 'month_basis' && $listen['basis'] !== null) {
        $p['value'] = $listen['basis'];
    }
    if ($listen['on'] && is_array($p)) {
        $forced = ['income_metrics_off' => 'off', 'income_staff_detail' => 'staff', 'income_goods_detail' => 'goods'];
        $key = (string)($p['key'] ?? '');
        if (isset($forced[$key]) && $listen[$forced[$key]] !== null) {
            $p['value'] = $listen[$forced[$key]];
        }
    }
    return $p;
});

$created = ['moves' => [], 'types' => [], 'accounts' => []];
$cleaned = false;
/** Removes every fixture (plans of the scenario months, rates rows of the fixture specialist, DPS); steps are isolated. */
$cleanup = static function () use (&$created, &$listen, &$cleaned, $pdo, $ym, $bwJul, $bwAug, $cfgYm, $staffId): void {
    if ($cleaned) {
        return;
    }
    $cleaned = true;
    $listen['on'] = false;
    $listen['off'] = $listen['staff'] = $listen['goods'] = null; // forced settings are gone with the listener gate
    $step = static function (callable $fn): void {
        try {
            $fn();
        } catch (Throwable $e) {
            echo 'WARN cleanup: ' . $e->getMessage() . "\n";
        }
    };
    foreach ([$ym, $bwJul, $bwAug, $cfgYm] as $month) {
        $step(static function () use ($month): void {
            BudgetIncomePlansRepository::purgeMonth($month, BudgetBranch::ALL);
        });
    }
    $step(static function () use ($pdo, $staffId): void {
        if (Database::tableExists('base_staff_plans')) {
            $pdo->prepare('DELETE FROM base_staff_plans WHERE ID_OPERATOR = ?')->execute([$staffId]);
        }
    });
    $step(static function () use ($pdo, $created): void {
        if ($created['moves'] !== []) {
            $ph = implode(',', array_fill(0, count($created['moves']), '?'));
            $pdo->prepare("DELETE FROM base_account_moves WHERE ID IN ($ph)")->execute($created['moves']);
        }
        if ($created['accounts'] !== []) {
            $ph = implode(',', array_fill(0, count($created['accounts']), '?'));
            $pdo->prepare("DELETE FROM base_account_moves WHERE ID_ACCOUNT IN ($ph)")->execute($created['accounts']);
        }
    });
    $step(static function () use ($created): void {
        AccountMoveTypesRepository::deleteByIds($created['types']);
    });
    $step(static function () use ($created): void {
        LedgerAccountsRepository::deleteByIds($created['accounts']);
    });
};
// also covers a fatal error / exit inside the scenarios
register_shutdown_function($cleanup);

try {
    $listen['on'] = true;
    BudgetIncomeMetrics::flush(); // re-collect the registry with the counting wrappers and the probe metric
    BudgetIncomePlansRepository::purgeMonth($ym, BudgetBranch::ALL);
    BudgetIncomePlansRepository::purgeMonth($bwJul, BudgetBranch::ALL);
    BudgetIncomePlansRepository::purgeMonth($bwAug, BudgetBranch::ALL);
    BudgetIncomePlansRepository::purgeMonth($cfgYm, BudgetBranch::ALL);

    // 1. Registry
    $by = BudgetIncomeMetrics::byId();
    $assert(isset($by['services'], $by['staff_load'], $by['clients_new'], $by['income_cash'], $by['sg:*']), 'metrics: neutral built-ins registered');
    $assert(BudgetIncomeMetrics::isDerived('services') && BudgetIncomeMetrics::isDerived('staff:5') && !BudgetIncomeMetrics::isDerived($sg), 'metrics: derived flags (services, staff:*) vs editable sg:*');
    $assert(!BudgetIncomeMetrics::isPlannable('certificates_net') && !BudgetIncomeMetrics::isPlannable('zz_unknown'), 'metrics: fact-only and unknown ids are not plannable');
    $json = json_encode(BudgetIncomeMetrics::describe());
    $assert(is_string($json) && strpos($json, 'label_key') !== false, 'metrics: describe() is JSON-safe');

    // 2. Month plan: staff-derived + plain metrics, branch 0
    BudgetIncomePlansRepository::saveMonth($ym, [
        ['metric_id' => $sg, 'plan_amount' => 120000, 'plan_count' => 40],
        ['metric_id' => 'leads', 'plan_amount' => 0, 'plan_count' => 300],
        ['metric_id' => 'ads_spend', 'plan_amount' => 50000],
        ['metric_id' => 'zz_unknown', 'plan_amount' => 1],
        ['metric_id' => 'certificates_net', 'plan_amount' => 1],
    ], 'zz income chk', true, 0);
    $month = BudgetIncomePlansRepository::findMonth($ym, 0);
    $l = (array)($month['lines'] ?? []);
    $assert($month !== null && (int)$month['branch_id'] === 0 && (string)$month['note'] === 'zz income chk', 'save: month plan persisted on branch 0');
    $assert(abs((float)($l[$sg]['plan_amount'] ?? 0) - 120000) < 0.01, 'save: sg line stored');
    $assert(abs((float)($l['staff:' . $staffId]['plan_amount'] ?? 0) - 120000) < 0.01, 'derived: staff:* rebuilt from sg');
    $assert(abs((float)($l['good:' . $goodId]['plan_amount'] ?? 0) - 120000) < 0.01, 'derived: good:* rebuilt from sg');
    $assert(abs((float)($l['services']['plan_amount'] ?? 0) - 120000) < 0.01 && abs((float)($l['services']['plan_count'] ?? 0) - 40) < 0.01, 'derived: services = Σ sg');
    $assert(abs((float)($l['staff_load']['plan_count'] ?? 0) - 1) < 0.01, 'derived: staff_load counts specialists');
    $assert(abs((float)($l['avg_check']['plan_amount'] ?? 0) - 3000) < 0.01, 'derived: avg_check = services / count');
    $assert(abs((float)($l['leads']['plan_count'] ?? 0) - 300) < 0.01 && abs((float)($l['ads_spend']['plan_amount'] ?? 0) - 50000) < 0.01, 'save: plain metrics stored');
    $assert(!isset($l['zz_unknown']) && !isset($l['certificates_net']), 'save: unknown / fact-only metrics dropped');
    $assert(BudgetIncomePlansRepository::monthServicesRevenue($ym, 0) === 120000.0, 'monthServicesRevenue = services');

    $weeks = BudgetPeriods::weeksInMonth($ym);
    $sum = 0.0;
    foreach ($weeks as $w) {
        $sum += (float)(BudgetIncomePlansRepository::effectiveLines($ym, 'weeks', $w['week_start'], 0)[$sg]['plan_amount'] ?? 0);
    }
    $assert($weeks !== [] && abs($sum - 120000) < 0.05, 'weeks: open weeks carry the month plan (Σ = month)');

    // 3. budget.income.saved payload
    $ev = end($listen['saved']) ?: [];
    $assert(($ev['ym'] ?? '') === $ym && (int)($ev['branch_id'] ?? -9) === 0, 'event: ym + branch_id');
    $assert(abs((float)($ev['by_staff'][$staffId] ?? 0) - 120000) < 0.01, 'event: by_staff from staff:* lines');
    $assert(abs((float)($ev['by_staff_all'][$staffId] ?? 0) - 120000) < 0.01, 'event: by_staff_all');

    // 4. Edits
    try {
        BudgetIncomePlansRepository::applyMonthLineEdit($ym, 'services', 1.0);
        $assert(false, 'edit: derived services must be refused');
    } catch (InvalidArgumentException $e) {
        $assert(true, 'edit: derived services refused');
    }
    BudgetIncomePlansRepository::applyMonthLineEdit($ym, 'leads', 0.0, 320.0);
    $l = (array)(BudgetIncomePlansRepository::findMonth($ym, 0)['lines'] ?? []);
    $assert(abs((float)($l['leads']['plan_count'] ?? 0) - 320) < 0.01 && isset($l[$sg]), 'edit: month cell updated, other lines kept');
    $ws0 = (string)$weeks[0]['week_start'];
    BudgetIncomePlansRepository::applyWeekLineEdit($ws0, $sg, 10000.0, null, 0, $ym);
    $wsum = 0.0;
    foreach ($weeks as $w) {
        $wsum += (float)(BudgetIncomePlansRepository::findWeek($w['week_start'], 0, $ym)['lines'][$sg]['plan_amount'] ?? 0);
    }
    $l = (array)(BudgetIncomePlansRepository::findMonth($ym, 0)['lines'] ?? []);
    $assert(abs((float)($l[$sg]['plan_amount'] ?? 0) - $wsum) < 0.05 && abs((float)($l['services']['plan_amount'] ?? 0) - $wsum) < 0.05, 'edit: week cell → month = Σ weeks, totals rebuilt');

    // 5. Branch isolation
    $assert(BudgetIncomePlansRepository::findMonth($ym, $fakeBranch) === null, 'branch: other level sees no plan');
    $assert(BudgetIncomePlansRepository::effectiveLines($ym, 'weeks', $ws0, $fakeBranch) === [], 'branch: other level has no week lines');
    BudgetIncomePlansRepository::saveMonth($ym, [['metric_id' => 'ads_spend', 'plan_amount' => 1000]], '', true, $fakeBranch);
    $l0 = (array)(BudgetIncomePlansRepository::findMonth($ym, 0)['lines'] ?? []);
    $lb = (array)(BudgetIncomePlansRepository::findMonth($ym, $fakeBranch)['lines'] ?? []);
    $la = BudgetIncomePlansRepository::findMonth($ym, BudgetBranch::ALL);
    $assert(abs((float)($l0['ads_spend']['plan_amount'] ?? 0) - 50000) < 0.01 && count($lb) === 1, 'branch: levels stored apart');
    $assert($la !== null && (int)$la['branch_id'] === BudgetBranch::ALL && abs((float)($la['lines']['ads_spend']['plan_amount'] ?? 0) - 51000) < 0.01, 'branch: all levels = sum');
    $ev = end($listen['saved']) ?: [];
    $assert((int)($ev['branch_id'] ?? 0) === $fakeBranch && ($ev['by_staff'] ?? null) === [] && isset($ev['by_staff_all'][$staffId]), 'event: by_staff per level, by_staff_all across levels');
    try {
        BudgetIncomePlansRepository::saveMonth($ym, [['metric_id' => 'leads', 'plan_count' => 1]], '', false, BudgetBranch::ALL);
        $assert(false, 'branch: all levels must be read only');
    } catch (InvalidArgumentException $e) {
        $assert(true, 'branch: all levels read only');
    }
    $r = BudgetIncomeAgent::save($ym, BudgetBranch::ALL, ['metric_id' => 'leads', 'plan_count' => 1]);
    $assert(empty($r['ok']) && (int)$r['http'] === 400, 'agent.save: all levels → 400');
    $r = BudgetIncomeAgent::get($ym, 0);
    $assert(!empty($r['ok']) && isset($r['plan']['lines'][$sg], $r['facts']['metrics'], $r['link']['status']) && is_string(json_encode($r)), 'agent.get: plan + facts + link, JSON-safe');
    $r = BudgetIncomeAgent::weeks($ym, 0);
    $assert(!empty($r['ok']) && count($r['matrix']['weeks'] ?? []) === count($weeks) && is_array($r['matrix']['metric_rows'] ?? null), 'agent.weeks: matrix');

    // 6. purgeMonth
    BudgetIncomePlansRepository::purgeMonth($ym, 0);
    $assert(BudgetIncomePlansRepository::findMonth($ym, 0) === null && BudgetIncomePlansRepository::findWeek($ws0, 0, $ym) === null, 'purge: level 0 month + weeks removed');
    $assert(BudgetIncomePlansRepository::findMonth($ym, $fakeBranch) !== null, 'purge: other level kept');
    BudgetIncomePlansRepository::purgeMonth($ym, BudgetBranch::ALL);
    $st = $pdo->prepare('SELECT COUNT(*) FROM base_budget_income_plans WHERE PERIOD_YM = ?');
    $st->execute([$ym]);
    $assert((int)$st->fetchColumn() === 0, 'purge: all levels removed');

    // 6b. Border week under both month bases. 2031-07-28 (Mon) .. 2031-08-03: 4 July days + 3 August days.
    $bw = '2031-07-28';
    $assert(BudgetPeriods::weekStart($bw) === $bw && date('Y-m', (int)strtotime($bw . ' +3 days')) === $bwJul, 'border week: fixture week is a Monday with its Thursday in July');
    $weekRows = static function (string $month, string $week) use ($pdo): int {
        $st = $pdo->prepare("SELECT COUNT(*) FROM base_budget_income_plans WHERE GRAIN = 'week' AND PERIOD_YM = ? AND WEEK_START = ?");
        $st->execute([$month, $week]);
        return (int)$st->fetchColumn();
    };
    $allRows = static function (string $month) use ($pdo): int {
        $st = $pdo->prepare('SELECT COUNT(*) FROM base_budget_income_plans WHERE PERIOD_YM = ?');
        $st->execute([$month]);
        return (int)$st->fetchColumn();
    };
    $weekPlan = static function (string $month, string $week, string $mid = '') use ($sg): float {
        $mid = $mid !== '' ? $mid : $sg;
        return (float)(BudgetIncomePlansRepository::effectiveLines($month, 'weeks', $week, 0)[$mid]['plan_amount'] ?? 0);
    };
    $weeksSum = static function (string $month, ?string $mid = null) use ($sg): float {
        $sum = 0.0;
        foreach (BudgetIncomePlansRepository::monthWeeks($month, 0) as $w) {
            $sum += (float)(BudgetIncomePlansRepository::effectiveLines($month, 'weeks', $w['week_start'], 0)[$mid ?? $sg]['plan_amount'] ?? 0);
        }
        return round($sum, 2);
    };
    $monthSg = static function (string $month) use ($sg): float {
        return (float)(BudgetIncomePlansRepository::findMonth($month, 0)['lines'][$sg]['plan_amount'] ?? 0);
    };
    $line = static function (float $amount) use ($sg): array {
        return [['metric_id' => $sg, 'plan_amount' => $amount, 'plan_count' => 10]];
    };

    // calendar: each month owns a clipped copy of the border week
    $listen['basis'] = 'calendar';
    $calJul = BudgetPeriods::weeksInMonth($bwJul, 'calendar');
    $calAug = BudgetPeriods::weeksInMonth($bwAug, 'calendar');
    $assert(array_sum(array_column($calJul, 'days')) === 31 && array_sum(array_column($calAug, 'days')) === 31, 'calendar: week days sum to the month (31 / 31)');
    $jLast = $calJul[count($calJul) - 1];
    $aFirst = $calAug[0];
    $assert($jLast['week_start'] === $bw && $jLast['days'] === 4 && $aFirst['week_start'] === $bw && $aFirst['days'] === 3, 'calendar: border week is the last July and the first August week (4 + 3 days)');
    BudgetIncomePlansRepository::saveMonth($bwJul, $line(31000.0), 'zz income chk', true, 0);
    BudgetIncomePlansRepository::saveMonth($bwAug, $line(62000.0), 'zz income chk', true, 0);
    $assert($weekRows($bwJul, $bw) === 1 && $weekRows($bwAug, $bw) === 1, 'calendar: the border week has one row per month (PERIOD_YM = plan month)');
    $assert(abs($weekPlan($bwJul, $bw) - 4000.0) < 0.05 && abs($weekPlan($bwAug, $bw) - 6000.0) < 0.05, 'calendar: border week plan = in-month days only (July 4000, August 6000)');
    $assert(abs($weeksSum($bwJul) - 31000.0) < 0.05 && abs($weeksSum($bwAug) - 62000.0) < 0.05, 'calendar: Σ week plans = month plan, both months');
    $julBefore = $weekPlan($bwJul, $bw);
    BudgetIncomePlansRepository::saveMonth($bwAug, $line(93000.0), 'zz income chk', true, 0);
    $assert(abs($weekPlan($bwJul, $bw) - $julBefore) < 0.001 && abs($monthSg($bwJul) - 31000.0) < 0.01, 'calendar: re-saving August leaves July\'s share of the border week');
    $assert(abs($weekPlan($bwAug, $bw) - 9000.0) < 0.05 && abs($weeksSum($bwAug) - 93000.0) < 0.05, 'calendar: August share follows its own month plan');
    try {
        BudgetIncomePlansRepository::applyWeekLineEdit($bw, $sg, 1.0);
        $assert(false, 'calendar: week edit of a border week without ym must be refused');
    } catch (InvalidArgumentException $e) {
        $assert(true, 'calendar: week edit of a border week without ym refused');
    }
    try {
        BudgetIncomePlansRepository::saveWeek($bw, [], '', 0, '2031-09');
        $assert(false, 'calendar: week outside the given month must be refused');
    } catch (InvalidArgumentException $e) {
        $assert(true, 'calendar: week outside the given month refused');
    }
    BudgetIncomePlansRepository::applyWeekLineEdit($bw, $sg, 5000.0, null, 0, $bwAug);
    $assert(abs($weekPlan($bwAug, $bw) - 5000.0) < 0.001 && abs($weekPlan($bwJul, $bw) - $julBefore) < 0.001, 'calendar: edit of the August copy keeps July\'s copy');
    $assert(abs($monthSg($bwAug) - $weeksSum($bwAug)) < 0.05 && abs($monthSg($bwJul) - 31000.0) < 0.01, 'calendar: August month = Σ its weeks, July month unchanged');
    $lines = BudgetIncomePlansRepository::effectiveLines($bwAug, 'weeks', $bw, BudgetBranch::ALL);
    $assert(abs((float)($lines[$sg]['plan_amount'] ?? 0) - 5000.0) < 0.001, 'calendar: all-levels week view reads the month\'s own copy');
    // facts are collected over the clipped bounds
    $fJul = BudgetIncomeFacts::collectWeek($bw, 0, $bwJul);
    $fAug = BudgetIncomeFacts::collectWeek($bw, 0, $bwAug);
    $assert($fJul['from'] === '2031-07-28' && $fJul['to'] === '2031-07-31' && $fJul['period_ym'] === $bwJul, 'calendar: July week facts cover 28–31.07');
    $assert($fAug['from'] === '2031-08-01' && $fAug['to'] === '2031-08-03' && $fAug['period_ym'] === $bwAug, 'calendar: August week facts cover 01–03.08');
    $mx = BudgetIncomePlansRepository::weekMatrix($bwAug, 0);
    $assert(($mx['weeks'][0]['from'] ?? '') === '2031-08-01' && ($mx['weeks'][0]['to'] ?? '') === '2031-08-03' && (int)($mx['weeks'][0]['days'] ?? 0) === 3
        && ($mx['weeks'][0]['label'] ?? '') === '01.08–03.08', 'calendar: weekMatrix week is clipped to the month');
    $jMx = BudgetIncomePlansRepository::weekMatrix($bwJul, 0);
    $assert(array_sum(array_column($jMx['weeks'], 'days')) === 31, 'calendar: weekMatrix days sum to the month');
    $agent = BudgetIncomeAgent::save($bwAug, 0, ['metric_id' => $sg, 'plan_amount' => 4000, 'mode' => 'weeks', 'week' => $bw]);
    $assert(!empty($agent['ok']) && abs($weekPlan($bwAug, $bw) - 4000.0) < 0.001 && abs($weekPlan($bwJul, $bw) - $julBefore) < 0.001, 'agent.save: week cell carries ym (August copy only)');
    // purge: August only
    $julRows = $allRows($bwJul);
    BudgetIncomePlansRepository::purgeMonth($bwAug, 0);
    $assert($allRows($bwAug) === 0 && $weekRows($bwAug, $bw) === 0, 'calendar: purge August removes its month and weeks');
    $assert($allRows($bwJul) === $julRows && $weekRows($bwJul, $bw) === 1 && abs($weekPlan($bwJul, $bw) - $julBefore) < 0.001 && abs($monthSg($bwJul) - 31000.0) < 0.01, 'calendar: purge August leaves July intact (incl. the border week)');
    BudgetIncomePlansRepository::purgeMonth($bwJul, BudgetBranch::ALL);
    $assert($allRows($bwJul) === 0, 'calendar: July purged');

    // weeks (Thursday rule): the border week belongs to July only, whole week, as before
    $listen['basis'] = 'weeks';
    $wkJul = BudgetPeriods::weeksInMonth($bwJul, 'weeks');
    $wkAug = BudgetPeriods::weeksInMonth($bwAug, 'weeks');
    $assert(in_array($bw, array_column($wkJul, 'week_start'), true) && !in_array($bw, array_column($wkAug, 'week_start'), true), 'weeks: border week belongs to July only');
    BudgetIncomePlansRepository::saveMonth($bwJul, $line(31000.0), 'zz income chk', true, 0);
    BudgetIncomePlansRepository::saveMonth($bwAug, $line(62000.0), 'zz income chk', true, 0);
    $assert($weekRows($bwJul, $bw) === 1 && $weekRows($bwAug, $bw) === 0, 'weeks: border week row is keyed by the Thursday month');
    $assert(abs($weeksSum($bwJul) - 31000.0) < 0.05 && abs($weeksSum($bwAug) - 62000.0) < 0.05, 'weeks: Σ week plans = month plan, both months');
    $dJul = array_sum(array_column($wkJul, 'days'));
    $wDays = (int)($wkJul[count($wkJul) - 1]['days'] ?? 0);
    $assert(abs($weekPlan($bwJul, $bw) - 31000.0 * $wDays / $dJul) < 0.05, 'weeks: week share = days in month / Σ days (unchanged)');
    $f = BudgetIncomeFacts::collectWeek($bw, 0);
    $assert($f['from'] === '2031-07-28' && $f['to'] === '2031-08-03' && $f['period_ym'] === $bwJul, 'weeks: week facts cover the whole Monday–Sunday week');
    BudgetIncomePlansRepository::applyWeekLineEdit($bw, $sg, 2500.0);
    $assert(abs($weekPlan($bwJul, $bw) - 2500.0) < 0.001 && abs($monthSg($bwJul) - $weeksSum($bwJul)) < 0.05 && $weekRows($bwAug, $bw) === 0, 'weeks: week edit without ym works (Thursday month), month = Σ weeks');
    BudgetIncomePlansRepository::saveWeek($bw, [], '', 0);
    $assert(BudgetIncomePlansRepository::findWeek($bw, 0) !== null && BudgetIncomePlansRepository::findWeek($bw, 0, $bwJul) !== null, 'weeks: findWeek with and without ym');
    BudgetIncomePlansRepository::purgeMonth($bwAug, 0);
    $assert($allRows($bwAug) === 0 && $allRows($bwJul) > 0, 'weeks: purge August leaves July');
    BudgetIncomePlansRepository::purgeMonth($bwJul, BudgetBranch::ALL);
    $assert($allRows($bwJul) === 0, 'weeks: July purged');
    $listen['basis'] = null;

    // 6b. Manageable planning: income_metrics_off / income_staff_detail / income_goods_detail
    $cfg = static function (?array $off, ?string $staff = null, ?string $goods = null) use (&$listen): void {
        $listen['off'] = $off;
        $listen['staff'] = $staff;
        $listen['goods'] = $goods;
        BudgetIncomeMetrics::flush();
        BudgetIncomeFacts::flushCache();
    };
    $ids = static function (array $rows, string $key = 'id'): array {
        return array_map('strval', array_column($rows, $key));
    };
    $lines = static function (string $month) : array {
        return (array)(BudgetIncomePlansRepository::findMonth($month, 0)['lines'] ?? []);
    };
    $dbRows = static function (string $month, string $like) use ($pdo): int {
        $st = $pdo->prepare('SELECT COUNT(*) FROM base_budget_income_plan_lines l JOIN base_budget_income_plans p ON p.ID = l.ID_PLAN
            WHERE p.PERIOD_YM = ? AND p.ID_BRANCH = 0 AND p.GRAIN = ? AND l.METRIC_ID LIKE ?');
        $st->execute([$month, 'month', $like]);
        return (int)$st->fetchColumn();
    };
    $runs = static function () use (&$listen): array {
        return $listen['runs'];
    };
    $offIds = ['clients_new', 'clients_rebook', 'clients_repeat'];

    BudgetIncomeMetrics::flush();
    BudgetIncomeFacts::flushCache();
    $cfg(null);
    // defaults: everything stays as before
    $assert(BudgetIncomeMetrics::staffDetail() === 'by_service' && BudgetIncomeMetrics::goodsDetail() === 'on' && BudgetSettings::incomeMetricsOff() === [], 'cfg: defaults keep today\'s behavior');
    $assert(BudgetIncomeMetrics::disabledList() === [] && BudgetIncomeMetrics::isEnabled('clients_new') && isset(BudgetIncomeMetrics::byId()['zz_probe']), 'cfg: nothing disabled by default, event metric appears automatically');
    BudgetIncomeFacts::collectMonth($cfgYm, 0);
    $assert(($runs()['zz_probe'] ?? 0) >= 1, 'cfg: enabled metric collector runs');

    // plan with the three client metrics while they are on
    BudgetIncomePlansRepository::saveMonth($cfgYm, [
        ['metric_id' => $sg, 'plan_amount' => 120000, 'plan_count' => 40],
        ['metric_id' => 'leads', 'plan_amount' => 0, 'plan_count' => 300],
        ['metric_id' => 'clients_new', 'plan_amount' => 0, 'plan_count' => 50],
        ['metric_id' => 'clients_repeat', 'plan_amount' => 0, 'plan_count' => 20],
    ], 'zz cfg', true, 0);
    $l = $lines($cfgYm);
    $assert(isset($l['clients_new'], $l['clients_repeat'], $l['leads']), 'cfg: client metrics planned while enabled');

    // --- off-list: clients_new / clients_rebook / clients_repeat + the probe
    $cfg(array_merge($offIds, ['zz_probe']));
    $assert(array_diff($offIds, array_keys(BudgetIncomeMetrics::byId())) === $offIds && !array_intersect($offIds, $ids(BudgetIncomeMetrics::catalog())), 'cfg off: hidden in byId/catalog');
    $assert(!array_intersect($offIds, $ids(BudgetIncomeMetrics::describe())) && array_intersect($offIds, $ids(BudgetIncomeMetrics::describe(true))) === $offIds, 'cfg off: describe() lists enabled only, describe(true) everything');
    $dis = BudgetIncomeMetrics::disabledList();
    $assert(array_values(array_intersect($ids($dis), $offIds)) === $offIds && ($dis[0]['reason'] ?? '') === 'off', 'cfg off: disabledList carries ids + reason');
    $assert(!BudgetIncomeMetrics::isEnabled('clients_new') && !BudgetIncomeMetrics::isPlannable('clients_new') && !BudgetIncomeMetrics::isEditable('clients_new') && BudgetIncomeMetrics::isEnabled('leads'), 'cfg off: isEnabled / isPlannable / isEditable');
    $assert(BudgetIncomeMetrics::match('clients_new') !== null, 'cfg off: match() still resolves a disabled id (clear error instead of "unknown")');
    $before = $runs();
    $facts = BudgetIncomeFacts::collectMonth($cfgYm, 0);
    $after = $runs();
    $delta = 0;
    foreach (array_merge($offIds, ['zz_probe']) as $mid) {
        $delta += ($after[$mid] ?? 0) - ($before[$mid] ?? 0);
    }
    $assert($delta === 0 && !array_intersect(array_merge($offIds, ['zz_probe']), array_keys($facts['metrics'])) && isset($facts['metrics']['leads']), 'cfg off: facts collectors of disabled metrics do not run (perf)');
    $m = BudgetIncomePlansRepository::weekMatrix($cfgYm, 0);
    $assert(!array_intersect($offIds, $ids((array)($m['metric_rows'] ?? []), 'metric_id')) && in_array('leads', $ids((array)$m['metric_rows'], 'metric_id'), true), 'cfg off: matrix has no disabled rows');
    $agent = BudgetIncomeAgent::get($cfgYm, 0);
    $assert(!isset($agent['plan_lines']['clients_new']) && isset($agent['plan_lines']['leads']) && !array_intersect($offIds, $ids($agent['metrics']))
        && array_values(array_intersect($ids($agent['disabled_metrics']), $offIds)) === $offIds
        && $agent['income_settings']['income_metrics_off'] === array_merge($offIds, ['zz_probe']), 'cfg off: agent get → only enabled lines/metrics + disabled_metrics + income_settings');
    $asStaff = static function (callable $fn) use ($uid) {
        return Auth::runAs($uid, $fn);
    };
    $r = $asStaff(static fn() => $call('GET', '/budget/income', ['ym' => $cfgYm]));
    $assert($r['ok'] && array_values(array_intersect($ids((array)($r['payload']['disabled_metrics'] ?? [])), $offIds)) === $offIds, 'cfg off: JSON route exposes disabled_metrics');

    // hidden, not deleted: stored lines survive, are excluded, and come back
    $assert(!isset($lines($cfgYm)['clients_new']) && $dbRows($cfgYm, 'clients\\_%') >= 2, 'cfg off: stored lines hidden but kept in the DB');
    BudgetIncomePlansRepository::saveMonth($cfgYm, [
        ['metric_id' => $sg, 'plan_amount' => 120000, 'plan_count' => 40],
        ['metric_id' => 'leads', 'plan_amount' => 0, 'plan_count' => 310],
        ['metric_id' => 'clients_new', 'plan_amount' => 0, 'plan_count' => 999],
        ['metric_id' => 'clients_rebook', 'plan_amount' => 0, 'plan_count' => 5],
    ], 'zz cfg', true, 0);
    $assert($dbRows($cfgYm, 'clients\\_rebook') === 0 && $dbRows($cfgYm, 'clients\\_new') === 1 && $dbRows($cfgYm, 'clients\\_repeat') === 1, 'cfg off: whole-month save silently drops disabled lines and keeps stored ones');
    $assert(abs((float)($lines($cfgYm)['leads']['plan_count'] ?? 0) - 310) < 0.01, 'cfg off: enabled lines still save');
    try {
        BudgetIncomePlansRepository::applyMonthLineEdit($cfgYm, 'clients_new', 0.0, 77.0);
        $assert(false, 'cfg off: single-cell edit of a disabled metric must throw');
    } catch (InvalidArgumentException $e) {
        $assert($e->getMessage() === t('budget.income.err.metric_off', ['id' => 'clients_new']), 'cfg off: single-cell edit → metric_off error');
    }
    $ws = '';
    foreach (BudgetIncomePlansRepository::monthWeeks($cfgYm, 0) as $w) {
        if ((int)$w['days'] === 7) {
            $ws = (string)$w['week_start'];
            break;
        }
    }
    try {
        BudgetIncomePlansRepository::applyWeekLineEdit($ws, 'clients_new', 0.0, 3.0, 0, $cfgYm);
        $assert(false, 'cfg off: week edit of a disabled metric must throw');
    } catch (InvalidArgumentException $e) {
        $assert($e->getMessage() === t('budget.income.err.metric_off', ['id' => 'clients_new']), 'cfg off: week-cell edit → metric_off error');
    }
    $r = $asStaff(static fn() => $call('POST', '/budget/income', ['ym' => $cfgYm, 'action' => 'save_cell', 'metric_id' => 'clients_new', 'value' => '5']));
    $assert(!$r['ok'] && $r['http'] === 400 && strpos($r['error'], t('budget.income.err.metric_off', ['id' => 'clients_new'])) !== false, 'cfg off: agent cell edit → 400 metric_off');
    $draftFromFacts = new ReflectionMethod(BudgetIncomeAutofill::class, 'draftFromFacts');
    $factsIn = ['metrics' => [
        'clients_new' => ['available' => true, 'amount' => 0.0, 'count' => 10.0],
        'leads' => ['available' => true, 'amount' => 0.0, 'count' => 30.0],
    ], 'staff' => [['user_id' => $staffId, 'amount' => 1000.0, 'count' => 4.0]], 'staff_goods' => [], 'goods' => []];
    $draft = $draftFromFacts->invoke(null, $factsIn, 1.0);
    $assert(!isset($draft['clients_new']) && isset($draft['leads']), 'cfg off: autofill leaves disabled metrics out');

    $cfg(null);
    $l = $lines($cfgYm);
    $assert(abs((float)($l['clients_new']['plan_count'] ?? 0) - 50) < 0.01 && abs((float)($l['clients_repeat']['plan_count'] ?? 0) - 20) < 0.01 && !isset($l['clients_rebook']), 're-enable: stored lines come back, dropped ones stay dropped');
    $assert(isset(BudgetIncomeMetrics::byId()['zz_probe']) && BudgetIncomeMetrics::disabledList() === [], 're-enable: catalog restored');

    // --- requires: sg:* off → everything computed from it is hidden
    $cfg(['sg:*']);
    $reasons = [];
    foreach (BudgetIncomeMetrics::disabledList() as $d) {
        $reasons[(string)$d['id']] = (string)$d['reason'];
    }
    $assert(($reasons['sg:*'] ?? '') === 'off' && ($reasons['good:*'] ?? '') === 'requires' && ($reasons['staff:*'] ?? '') === 'requires'
        && ($reasons['services'] ?? '') === 'requires' && ($reasons['avg_check'] ?? '') === 'requires', 'requires: sg:* off hides staff:*, good:*, services, avg_check');
    $assert(!BudgetIncomeMetrics::isEnabled('staff_load') && BudgetIncomeMetrics::isEnabled('leads') && BudgetIncomePlansRepository::monthServicesRevenue($cfgYm, 0) === null, 'requires: derived totals gone, plain metrics stay');
    $assert(BudgetIncomeLink::check($cfgYm, 0)['income'] === null, 'link: check uses the enabled set (services off → no plan to compare)');
    $cfg(null);

    // --- goods off
    $cfg(null, null, 'off');
    $assert(!isset(BudgetIncomeMetrics::byId()['good:*']) && !isset(BudgetIncomeMetrics::byId()['cat:*']) && isset(BudgetIncomeMetrics::byId()['sg:*']), 'goods off: good:* / cat:* hidden');
    $assert(!array_filter(array_keys($lines($cfgYm)), static fn($k) => strpos((string)$k, 'good:') === 0) && BudgetIncomeFacts::collectMonth($cfgYm, 0)['goods'] === [], 'goods off: no goods lines / facts');
    $cfg(null);
    $assert(isset($lines($cfgYm)['good:' . $goodId]), 'goods on again: stored good lines come back');

    // --- staff detail total: only staff:* are planned
    $cfg(null, 'total');
    $assert(BudgetIncomeMetrics::staffDetail() === 'total' && !BudgetIncomeMetrics::isEnabled($sg) && BudgetIncomeMetrics::isEditable('staff:' . $staffId) && !BudgetIncomeMetrics::isDerived('staff:' . $staffId), 'total: sg:* off, staff:* editable (not derived)');
    $assert(BudgetIncomeMetrics::isEnabled('services') && BudgetIncomeMetrics::isDerived('services') && !BudgetIncomeMetrics::isEnabled('good:' . $goodId), 'total: totals still derived, good:* hidden (needs sg)');
    $reasons = [];
    foreach (BudgetIncomeMetrics::disabledList() as $d) {
        $reasons[(string)$d['id']] = (string)$d['reason'];
    }
    $assert(($reasons['sg:*'] ?? '') === 'mode' && ($reasons['good:*'] ?? '') === 'requires', 'total: reasons mode / requires');
    $l = $lines($cfgYm);
    $assert(!array_filter(array_keys($l), static fn($k) => strpos((string)$k, 'sg:') === 0) && $dbRows($cfgYm, 'sg:%') === 1, 'total: sg:* rows hidden from the plan, stored in the DB');
    $before = $runs();
    BudgetIncomeFacts::collectMonth($cfgYm, 0);
    $assert(($runs()['sg:*'] ?? 0) === ($before['sg:*'] ?? 0), 'total: sg:* facts are not collected');
    $m = BudgetIncomePlansRepository::weekMatrix($cfgYm, 0);
    $kinds = array_count_values(array_map('strval', array_column((array)$m['staff_rows'], 'kind')));
    $assert(($kinds['sg'] ?? 0) === 0 && ($kinds['staff'] ?? 0) >= 1 && (array)$m['good_rows'] === [], 'total: matrix has staff rows only (no specialist × service, no goods rows)');
    $staffRow = null;
    foreach ((array)$m['staff_rows'] as $row) {
        if (($row['metric_id'] ?? '') === 'staff:' . $staffId) {
            $staffRow = $row;
        }
    }
    $assert($staffRow !== null && !empty($staffRow['editable']) && empty($staffRow['derived']), 'total: staff row is editable in the matrix');
    $listen['saved'] = [];
    BudgetIncomePlansRepository::saveMonth($cfgYm, [
        ['metric_id' => 'staff:' . $staffId, 'plan_amount' => 90000, 'plan_count' => 30],
        [ 'metric_id' => $sg, 'plan_amount' => 5, 'plan_count' => 1],
        ['metric_id' => 'leads', 'plan_amount' => 0, 'plan_count' => 310],
    ], 'zz cfg', true, 0);
    $l = $lines($cfgYm);
    $assert(abs((float)($l['staff:' . $staffId]['plan_amount'] ?? 0) - 90000) < 0.01 && abs((float)($l['services']['plan_amount'] ?? 0) - 90000) < 0.01
        && abs((float)($l['services']['plan_count'] ?? 0) - 30) < 0.01 && abs((float)($l['avg_check']['plan_amount'] ?? 0) - 3000) < 0.01 && abs((float)($l['staff_load']['plan_count'] ?? 0) - 1) < 0.01, 'total: services / staff_load / avg_check derived from staff:*');
    $assert($dbRows($cfgYm, 'sg:%') === 1 && !isset($l[$sg]), 'total: incoming sg line dropped, stored one kept');
    $ev = end($listen['saved']) ?: [];
    $assert(($ev['ym'] ?? '') === $cfgYm && abs((float)($ev['by_staff'][$staffId] ?? 0) - 90000) < 0.01 && abs((float)($ev['by_staff_all'][$staffId] ?? 0) - 90000) < 0.01, 'total: budget.income.saved by_staff / by_staff_all from the staff rows');
    BudgetIncomePlansRepository::applyMonthLineEdit($cfgYm, 'staff:' . $staffId, 100000.0, 31.0);
    $assert(abs(BudgetIncomePlansRepository::monthServicesRevenue($cfgYm, 0) - 100000.0) < 0.01, 'total: staff:* month cell is editable, services follows');
    if ($ws !== '') {
        BudgetIncomePlansRepository::applyWeekLineEdit($ws, 'staff:' . $staffId, 5000.0, null, 0, $cfgYm);
        $wsum = 0.0;
        foreach (BudgetIncomePlansRepository::monthWeeks($cfgYm, 0) as $w) {
            $wsum += (float)(BudgetIncomePlansRepository::findWeek((string)$w['week_start'], 0, $cfgYm)['lines']['staff:' . $staffId]['plan_amount'] ?? 0);
        }
        $l = $lines($cfgYm);
        $assert(abs((float)($l['staff:' . $staffId]['plan_amount'] ?? 0) - $wsum) < 0.05 && abs((float)($l['services']['plan_amount'] ?? 0) - $wsum) < 0.05
            && abs((float)(BudgetIncomePlansRepository::findWeek($ws, 0, $cfgYm)['lines']['staff:' . $staffId]['plan_amount'] ?? 0) - 5000) < 0.01, 'total: week edit of staff:* → month = Σ weeks, totals rebuilt');
    }
    $draft = $draftFromFacts->invoke(null, $factsIn + ['staff_goods' => [['user_id' => $staffId, 'good_id' => $goodId, 'amount' => 1000.0, 'count' => 4.0]]], 1.0);
    $dl = array_map('strval', array_column($draft, 'metric_id'));
    $assert(in_array('staff:' . $staffId, $dl, true) && !array_filter($dl, static fn($k) => strpos($k, 'sg:') === 0), 'total: autofill proposes staff:* lines, no sg:*');
    $cfg(null);
    $l = $lines($cfgYm);
    $assert(abs((float)($l[$sg]['plan_amount'] ?? 0) - 120000) < 0.01, 'back to by_service: stored sg lines show again (totals recompute from them on the next save)');
    BudgetIncomePlansRepository::saveMonth($cfgYm, array_values($l), 'zz cfg', true, 0);
    $assert(abs((float)($lines($cfgYm)['staff:' . $staffId]['plan_amount'] ?? 0) - 120000) < 0.01, 'back to by_service: next save rebuilds staff:* from sg:*');

    // settings validation: unknown ids / values are refused before anything is written
    foreach ([['income_metrics_off' => ['zz_nope']], ['income_staff_detail' => 'bad'], ['income_goods_detail' => 'maybe']] as $bad) {
        $threw = false;
        try {
            BudgetSettings::save($bad);
        } catch (InvalidArgumentException $e) {
            $threw = true;
        }
        $assert($threw, 'settings: invalid ' . key($bad) . ' refused');
    }
    $r = $asStaff(static fn() => $call('GET', '/budget/settings'));
    $assert($r['ok'] && is_array($r['payload']['income_metrics'] ?? null) && in_array('clients_new', $ids($r['payload']['income_metrics']), true) && isset($r['payload']['settings']['income_staff_detail']), 'settings: JSON exposes income_metrics + the new keys');
    $cfg(null);

    // 7. Facts: floats, off modules unavailable
    $facts = BudgetIncomeFacts::collectMonth(date('Y-m'), 0);
    $floats = true;
    $offOk = true;
    foreach ($facts['metrics'] as $mid => $f) {
        $floats = $floats && is_float($f['amount']) && is_float($f['count']) && is_bool($f['available']);
        $m = BudgetIncomeMetrics::match((string)$mid);
        if ($m !== null && !$m['active'] && !empty($f['available'])) {
            $offOk = false;
        }
    }
    $assert($floats && count($facts['metrics']) >= 14, 'facts: every metric returns float amount/count');
    $assert($offOk, 'facts: metrics of disabled modules are unavailable');
    $assert(is_float($facts['bridge']['residual']) && is_array($facts['staff']) && is_array($facts['goods']), 'facts: bridge + breakdowns');
    $fb = BudgetIncomeFacts::collectMonth(date('Y-m'), $fakeBranch);
    $assert(empty($fb['metrics']['programs']['available']) && empty($fb['metrics']['bonuses_net']['available']), 'facts: network-only metrics unavailable on a branch');
    if (BudgetBranch::isActive()) {
        $assert((float)$fb['metrics']['services']['amount'] === 0.0 && (float)$fb['metrics']['income_cash']['amount'] === 0.0, 'facts: unknown branch has no services / cash');
    }

    // 8. income_cash excludes unconfirmed DPS
    Auth::runAs($uid, static function () use ($assert, $call, &$created, $factYm): void {
        $before = BudgetIncomeFacts::collectMonth($factYm, BudgetBranch::ALL)['metrics']['income_cash']['amount'];
        $accountId = LedgerAccountsRepository::create(LedgerAccountsRepository::dataFromPost(['name' => 'zz budget income chk', 'enabled' => 1]));
        $created['accounts'][] = $accountId;
        $folder = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz bud income folder', 'direction' => 0, 'odds_type' => 1, 'enabled' => 1,
        ]));
        $created['types'][] = $folder;
        $type = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz bud income chk', 'direction' => 1, 'odds_type' => 1, 'enabled' => 1, 'pid' => $folder,
        ]));
        $created['types'][] = $type;
        foreach ([['1000', 0], ['500', 1]] as [$sum, $unconfirmed]) {
            $r = $call('POST', '/ledger/moves/new', [
                'account_id' => $accountId, 'type_id' => $type, 'direction' => 1, 'summ' => $sum,
                'descr' => 'zz bud income chk', 'dt' => $factYm . '-12T12:00', 'unconfirmed' => $unconfirmed,
            ]);
            if (!empty($r['payload']['id'])) {
                $created['moves'][] = (int)$r['payload']['id'];
            }
        }
        $assert(count($created['moves']) === 2, 'fixtures: 2 income DPS created');
        BudgetFact::flushCache();
        $after = BudgetIncomeFacts::collectMonth($factYm, BudgetBranch::ALL)['metrics']['income_cash']['amount'];
        $assert(abs(($after - $before) - 1000.0) < 0.01, 'facts: income_cash counts confirmed DPS only (Δ ' . ($after - $before) . ')');
    });
} catch (Throwable $e) {
    $assert(false, 'exception: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
}
$cleanup();
echo $failed === 0 ? "check-budget-income: OK\n" : "check-budget-income: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
