<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$year = (int)($_GET['year'] ?? date('Y'));
if ($year < 2000 || $year > 2100) {
    $year = (int)date('Y');
}

$abcdRows = AbcdEngine::typeRollup($year);
$abcdById = [];
foreach ($abcdRows as $r) {
    $abcdById[(int)$r['id']] = $r;
}

$financeRows = [];
$financeById = [];
$meta = [];
if (class_exists('FinanceBalanceRepository', false) && ModuleManager::isEnabled('finance')) {
    $report = FinanceBalanceRepository::buildDirections($year, []);
    $financeRows = is_array($report['summary'] ?? null) ? $report['summary'] : [];
    $meta = is_array($report['meta'] ?? null) ? $report['meta'] : [];
    foreach ($financeRows as $r) {
        $financeById[(int)($r['id'] ?? 0)] = $r;
    }
}

$ids = array_values(array_unique(array_merge(array_keys($abcdById), array_keys($financeById))));
sort($ids, SORT_NUMERIC);

$lines = [];
foreach ($ids as $id) {
    $a = $abcdById[$id] ?? null;
    $f = $financeById[$id] ?? null;
    $aRev = (float)($a['revenue'] ?? 0);
    $fRev = (float)($f['revenue'] ?? 0);
    $aPay = (float)($a['pay'] ?? 0);
    // Finance accrued is negative; compare magnitudes for delta.
    $fPay = abs((float)($f['direct_accrued'] ?? 0));
    $aMat = (float)($a['materials'] ?? 0);
    $fMat = abs((float)($f['direct_materials'] ?? 0));
    $name = (string)($a['name'] ?? $f['name'] ?? ('#' . $id));
    $lines[] = [
        'id' => $id,
        'name' => $name,
        'cogs_mode' => (string)($a['cogs_mode'] ?? $f['cogs_mode'] ?? ''),
        'abcd' => [
            'revenue' => $aRev,
            'materials' => $aMat,
            'pay' => $aPay,
            'contribution' => (float)($a['contribution'] ?? 0),
        ],
        'finance' => [
            'revenue' => $fRev,
            'materials' => $fMat,
            'pay' => $fPay,
            'contribution' => (float)($f['contribution'] ?? 0),
            'direct_dps' => (float)($f['direct_dps'] ?? 0),
            'allocated' => (float)($f['allocated'] ?? 0),
        ],
        'delta' => [
            'revenue' => round($aRev - $fRev, 2),
            'materials' => round($aMat - $fMat, 2),
            'pay' => round($aPay - $fPay, 2),
        ],
    ];
}

$payload = [
    'ok' => true,
    'year' => $year,
    'lines' => $lines,
    'meta' => [
        'payroll_gap' => is_array($meta['payroll'] ?? null) ? ($meta['payroll']['gap'] ?? null) : null,
        'cogs' => $meta['cogs'] ?? null,
        'finance_enabled' => ModuleManager::isEnabled('finance'),
    ],
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('reconcile', [
    'title' => t('abcd.reconcile.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('abcd.menu.matrix'), 'href' => '/abcd'],
        ['label' => t('abcd.reconcile.title'), 'current' => true],
    ]),
    'year' => $year,
    'lines' => $lines,
    'meta' => $payload['meta'],
], 'layout', 'abcd');
