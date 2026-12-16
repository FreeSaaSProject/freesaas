<?php
declare(strict_types=1);

$now = time();
$today = date('Y-m-d', $now);
$normalize = static function (string $raw, string $fallback): string {
    $raw = trim($raw);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) && strtotime($raw . ' 00:00:00') !== false) {
        return $raw;
    }

    return $fallback;
};
$dateFrom = $normalize((string)($_GET['date_from'] ?? ''), date('Y-m-d', $now - 29 * 86400));
$dateTo = $normalize((string)($_GET['date_to'] ?? ''), $today);
if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}
$fromTs = (int)strtotime($dateFrom . ' 00:00:00');
$toTs = (int)strtotime($dateTo . ' 00:00:00') + 86400;

// sales_sla.team sees the whole team (optional ?user_id=); sales_sla.view sees own deals only.
$isTeam = Auth::can('sales_sla.team');
$userId = $isTeam ? max(0, (int)($_GET['user_id'] ?? 0)) : Auth::userId();
$slaHours = SalesSlaConfig::slaHours();

$report = SalesSlaRepository::report($fromTs, $toTs, $userId, $slaHours, $now);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'user_id' => $userId,
        'scope' => $isTeam ? 'team' : 'own',
        'sla_hours' => $slaHours,
    ] + $report);
    return;
}

$staffOptions = $isTeam
    ? UsersRepository::staffFilterOptions(SalesSlaRepository::responsibleIds(), $userId)
    : [];

View::render('dashboard', [
    'title' => t('sales_sla.dashboard.title'),
    'report' => $report,
    'dateFrom' => $dateFrom,
    'dateTo' => $dateTo,
    'userId' => $userId,
    'isTeam' => $isTeam,
    'staffOptions' => $staffOptions,
    'slaHours' => $slaHours,
    'presets' => [
        'today' => [$today, $today],
        '7d' => [date('Y-m-d', $now - 6 * 86400), $today],
        '30d' => [date('Y-m-d', $now - 29 * 86400), $today],
        'month' => [date('Y-m-01', $now), $today],
    ],
    'hasActivity' => ModuleManager::isEnabled('activity') && Auth::can('activity.view'),
    'hasAcquisition' => ModuleManager::isEnabled('acquisition') && Auth::can('acquisition.view'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('sales_sla.menu.dashboard'), 'current' => true],
    ]),
], 'layout', 'sales_sla');
