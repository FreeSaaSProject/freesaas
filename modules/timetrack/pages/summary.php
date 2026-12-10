<?php
declare(strict_types=1);

$viewerId = Auth::userId();
$dateFrom = trim((string)($_GET['date_from'] ?? gmdate('Y-m-d', time() - 7 * 86400)));
$dateTo = trim((string)($_GET['date_to'] ?? gmdate('Y-m-d')));
$projectId = max(0, (int)($_GET['project_id'] ?? 0));
$userId = max(0, (int)($_GET['user_id'] ?? 0));
$source = trim((string)($_GET['source'] ?? ''));
$activity = trim((string)($_GET['activity_kind'] ?? ''));
$groupBy = trim((string)($_GET['group_by'] ?? 'project_user'));
if (!in_array($groupBy, ['project_user', 'user_project', 'project_chat', 'date_project'], true)) {
    $groupBy = 'project_user'; // same fallback as TimetrackRepository::summary()
}

$filters = [
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'project_id' => $projectId,
    'user_id' => $userId,
    'source' => $source,
    'activity_kind' => $activity,
    'group_by' => $groupBy,
];

$sum = TimetrackRepository::summary($filters, $viewerId);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'filters' => $filters,
        'totals' => $sum['totals'],
        'groups' => $sum['groups'],
    ]);
    return;
}

$projectsRes = ProjectsRepository::listProjects(['status' => 'all', 'limit' => 200], $viewerId, Auth::can('projects.view_all'));
$projNames = [];
foreach ($projectsRes['rows'] as $pr) {
    $projNames[(int)$pr['ID']] = (string)$pr['NAME'];
}
$projectOptions = ProjectsRepository::filterOptions(
    TimetrackRepository::visibleEntryProjectIds($viewerId),
    (int)$filters['project_id']
);
$userOptions = UsersRepository::staffFilterOptions(
    TimetrackRepository::visibleUserIds($viewerId),
    (int)$filters['user_id']
);
// Labels for grouped rows: only user-keyed group columns (project_user → g2, user_project → g1).
$userGroupCol = $groupBy === 'user_project' ? 'g1' : ($groupBy === 'project_user' ? 'g2' : '');
$groupUserIds = [];
if ($userGroupCol !== '') {
    foreach ($sum['groups'] as $g) {
        $groupUserIds[] = (int)$g[$userGroupCol];
    }
}
$staffNames = UsersRepository::staffNamesIncluding($groupUserIds);

View::render('summary', [
    'title' => t('timetrack.title.summary'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('timetrack.menu.summary'), 'current' => true],
    ]),
    'filters' => $filters,
    'totals' => $sum['totals'],
    'groups' => $sum['groups'],
    'projectOptions' => $projectOptions,
    'projNames' => $projNames,
    'userOptions' => $userOptions,
    'staffNames' => $staffNames,
    'canLog' => Auth::can('timetrack.log_own'),
], 'layout', 'timetrack');
