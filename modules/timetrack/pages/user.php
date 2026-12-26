<?php
declare(strict_types=1);

$targetUserId = (int)(Router::param('id') ?? 0);
$viewerId = Auth::userId();
if ($targetUserId <= 0) {
    $targetUserId = $viewerId;
}
if ($targetUserId !== $viewerId && !Auth::can('timetrack.view_all') && !Auth::can('timetrack.view_project')) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('timetrack.err.forbidden'), 403, ['code' => 'forbidden']);
        return;
    }
    flash_set('error', t('timetrack.err.forbidden'));
    redirect('/timetrack');
    return;
}

$date = trim((string)($_GET['date'] ?? gmdate('Y-m-d')));
$dateFrom = trim((string)($_GET['date_from'] ?? $date));
$dateTo = trim((string)($_GET['date_to'] ?? $date));

$entriesRes = TimetrackRepository::listEntries([
    'user_id' => $targetUserId,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'limit' => 200,
], $viewerId);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'user_id' => $targetUserId,
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'total' => $entriesRes['total'],
        'entries' => $entriesRes['rows'],
    ]);
    return;
}

$staffNames = UsersRepository::staffNamesIncluding([$targetUserId]);
$userName = $staffNames[$targetUserId] ?? ('#' . $targetUserId);

View::render('user', [
    'title' => t('timetrack.title.user') . ': ' . $userName,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('timetrack.menu.summary'), 'href' => '/timetrack'],
        ['label' => $userName, 'current' => true],
    ]),
    'targetUserId' => $targetUserId,
    'userName' => $userName,
    'dateFrom' => $dateFrom,
    'dateTo' => $dateTo,
    'rows' => $entriesRes['rows'],
], 'layout', 'timetrack');
