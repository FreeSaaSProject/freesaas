<?php
declare(strict_types=1);

$today = date('Y-m-d');
$date = ActivityRepository::normalizeYmd((string)($_GET['date'] ?? ''), $today);
$userId = max(0, (int)($_GET['user_id'] ?? 0));
$limit = max(1, min(1000, (int)($_GET['limit'] ?? 300)));

if ($userId < 1 && AgentHttp::wantsJson()) {
    AgentHttp::error(t('activity.day.err.user_required'), 400);
}
if ($userId < 1) {
    $userId = Auth::userId();
}

$detail = ActivityRepository::dayDetail($userId, $date, $limit);
$idleGapMin = ActivityConfig::idleGapMin();

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'user_id' => $detail['user_id'],
        'user_name' => $detail['user_name'],
        'date' => $detail['date'],
        'idle_gap_min' => $idleGapMin,
        'raw_retained_days' => $detail['raw_retained_days'],
        'day' => $detail['day'],
        'hourly' => $detail['hourly'],
        'breakdown' => $detail['breakdown'],
        'timeline' => $detail['timeline'],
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

$tsBase = strtotime($date . ' 12:00:00') ?: time();
$prevDate = date('Y-m-d', strtotime('-1 day', $tsBase));
$nextDate = date('Y-m-d', strtotime('+1 day', $tsBase));
$pageTitle = t('activity.day.title') . ' — ' . $detail['user_name'] . ' (' . $date . ')';

View::render('workday_day', [
    'title' => $pageTitle,
    'detail' => $detail,
    'userId' => $userId,
    'date' => $date,
    'prevDate' => $prevDate,
    'nextDate' => $nextDate,
    'staffOptions' => $staffOptions,
    'idleGapMin' => $idleGapMin,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('activity.menu.summary'), 'href' => '/security/workday?date_from=' . rawurlencode($date) . '&date_to=' . rawurlencode($date)],
        ['label' => $detail['user_name'] . ' · ' . $date, 'current' => true],
    ]),
], 'layout', 'security');
