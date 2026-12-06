<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

$year = (int)($_GET['year'] ?? 0);
$opiuMode = (string)($_GET['opiu_mode'] ?? 'accrual');
if ($opiuMode !== 'cash') {
    $opiuMode = 'accrual';
}

$branchId = isset($_GET['branch_id']) && (string)$_GET['branch_id'] !== ''
    ? (int)$_GET['branch_id']
    : null;

$opts = [
    'opiu_mode' => $opiuMode,
];
if ($branchId !== null) {
    $opts['branch_id'] = $branchId;
}

$report = FinanceBalanceRepository::build($year, 0, $opts);

if (!$wantsJson) {
    // Human UI for P&L lives on the classic balance page (cash/accrual toggle).
    $q = array_filter([
        'year' => $year > 0 ? $year : null,
        'opiu_mode' => $opiuMode !== 'cash' ? $opiuMode : null,
        'branch_id' => $branchId,
    ], static fn ($v) => $v !== null && $v !== '');
    redirect('/finance/balance' . ($q !== [] ? ('?' . http_build_query($q)) : ''));
}

AgentHttp::emit([
    'ok' => true,
    'opiu_mode' => $report['opiu_mode'] ?? $opiuMode,
    'opiu' => $report['opiu'] ?? [],
    'opiu_meta' => $report['opiu_meta'] ?? [],
    'opiu_override_counts' => $report['opiu_override_counts'] ?? [],
    'period_labels' => $report['period_labels'] ?? [],
    'year' => (int)($report['year'] ?? $year),
    'branch_id' => $branchId,
]);
