<?php
declare(strict_types=1);

$viewerId = Auth::userId();
$filters = [
    'date_from' => trim((string)($_GET['date_from'] ?? gmdate('Y-m-d', time() - 7 * 86400))),
    'date_to' => trim((string)($_GET['date_to'] ?? gmdate('Y-m-d'))),
    'project_id' => max(0, (int)($_GET['project_id'] ?? 0)),
    'user_id' => max(0, (int)($_GET['user_id'] ?? 0)),
    'source' => trim((string)($_GET['source'] ?? '')),
    'actor_kind' => trim((string)($_GET['actor_kind'] ?? '')),
    'limit' => max(1, min(200, (int)($_GET['limit'] ?? 50))),
    'offset' => max(0, (int)($_GET['offset'] ?? 0)),
];

$res = TimetrackRepository::listEntries($filters, $viewerId);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $res['total'],
        'items' => $res['rows'],
    ]);
    return;
}

$projectsRes = ProjectsRepository::listProjects(['status' => 'all', 'limit' => 200], $viewerId, Auth::can('projects.view_all'));
$projNames = [];
foreach ($projectsRes['rows'] as $pr) {
    $projNames[(int)$pr['ID']] = (string)$pr['NAME'];
}
$staffIds = array_map(static fn (array $r): int => (int)$r['USER_ID'], $res['rows']);
$staffNames = UsersRepository::staffNamesIncluding($staffIds);
$projectOptions = ProjectsRepository::filterOptions(
    TimetrackRepository::visibleEntryProjectIds($viewerId),
    (int)$filters['project_id']
);

View::render('entries', [
    'title' => t('timetrack.title.entries'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('timetrack.menu.entries'), 'current' => true],
    ]),
    'filters' => $filters,
    'rows' => $res['rows'],
    'projectOptions' => $projectOptions,
    'projNames' => $projNames,
    'staffNames' => $staffNames,
    'canLog' => Auth::can('timetrack.log_own'),
    'canEdit' => Auth::can('timetrack.edit_own'),
], 'layout', 'timetrack');
