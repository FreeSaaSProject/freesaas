<?php
declare(strict_types=1);

$today = date('Y-m-d');
$dateFrom = ActivityRepository::normalizeYmd((string)($_GET['date_from'] ?? ''), $today);
$dateTo = ActivityRepository::normalizeYmd((string)($_GET['date_to'] ?? ''), $dateFrom);
if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}
$userId = max(0, (int)($_GET['user_id'] ?? 0));

$summary = ActivityRepository::summaryRange($dateFrom, $dateTo, $userId);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'date_from' => $summary['date_from'],
        'date_to' => $summary['date_to'],
        'user_id' => $userId,
        'totals' => $summary['totals'],
        'items' => $summary['items'],
    ]);
}

$staffOptions = [];
foreach (UsersRepository::listEnabledStaff() as $u) {
    $uid = (int)$u['id'];
    $nm = trim((string)($u['name'] ?? ''));
    $staffOptions[$uid] = $nm !== '' ? $nm : (string)($u['login'] ?? ('#' . $uid));
}
if ($userId > 0 && !isset($staffOptions[$userId])) {
    $extra = UsersRepository::staffNamesIncluding([$userId]);
    if (isset($extra[$userId])) {
        $staffOptions[$userId] = $extra[$userId];
    }
}

$canManage = Auth::can('activity.manage') && Auth::capability('SUPERADMIN_ACCESS');

View::render('summary', [
    'title' => t('activity.summary.title'),
    'summary' => $summary,
    'dateFrom' => $summary['date_from'],
    'dateTo' => $summary['date_to'],
    'userId' => $userId,
    'staffOptions' => $staffOptions,
    'canManage' => $canManage,
    'today' => $today,
    'yesterday' => date('Y-m-d', strtotime('-1 day')),
    'weekStart' => date('Y-m-d', strtotime('-6 days')),
    'monthStart' => date('Y-m-01'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('activity.menu.summary'), 'current' => true],
    ]),
], 'layout', 'activity');
