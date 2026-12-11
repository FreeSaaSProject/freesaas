<?php
declare(strict_types=1);

$viewerId = Auth::userId();
$hasViewAll = Auth::can('projects.view_all');

$status = strtolower(trim((string)($_GET['status'] ?? 'active')));
if ($status !== 'all' && !in_array($status, ProjectsRepository::STATUSES, true)) {
    $status = 'active';
}
$q = trim((string)($_GET['q'] ?? ''));
$managerId = max(0, (int)($_GET['manager_id'] ?? 0));
$memberId = max(0, (int)($_GET['member_id'] ?? 0));
$limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
$offset = max(0, (int)($_GET['offset'] ?? 0));

$res = ProjectsRepository::listProjects([
    'status' => $status,
    'q' => $q,
    'manager_id' => $managerId,
    'member_id' => $memberId,
    'limit' => $limit,
    'offset' => $offset,
], $viewerId, $hasViewAll);

if (AgentHttp::wantsJson()) {
    $items = [];
    foreach ($res['rows'] as $row) {
        $item = ProjectsRepository::toCompactJson($row);
        $item['active_members_count'] = (int)($row['ACTIVE_MEMBERS_COUNT'] ?? 0);
        $items[] = $item;
    }
    AgentHttp::emit([
        'ok' => true,
        'total' => $res['total'],
        'limit' => $limit,
        'offset' => $offset,
        'items' => $items,
    ]);
    return;
}

$projectIds = array_values(array_map(static fn (array $r): int => (int)$r['ID'], $res['rows']));
$scope = ProjectsRepository::visibleStaffIds($viewerId, $hasViewAll);
$managerOptions = UsersRepository::staffFilterOptions($scope['managers'], $managerId);
$memberOptions = UsersRepository::staffFilterOptions($scope['members'], $memberId);

$enhanced = EventBus::emit('projects.list.enhance', [
    'project_ids' => $projectIds,
    'viewer_id' => $viewerId,
    'query' => $_GET,
    'filters_html' => [],
    'top_html' => [],
    'columns' => [],
]);
$extraFiltersHtml = is_array($enhanced['filters_html'] ?? null) ? $enhanced['filters_html'] : [];
$extraTopHtml = is_array($enhanced['top_html'] ?? null) ? $enhanced['top_html'] : [];
$extraColumns = is_array($enhanced['columns'] ?? null) ? $enhanced['columns'] : [];

View::render('list', [
    'title' => t('projects.title.list'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('projects.menu.list'), 'current' => true],
    ]),
    'rows' => $res['rows'],
    'total' => $res['total'],
    'filters' => [
        'status' => $status,
        'q' => $q,
        'manager_id' => $managerId,
        'member_id' => $memberId,
    ],
    'managerOptions' => $managerOptions,
    'memberOptions' => $memberOptions,
    'extraFiltersHtml' => $extraFiltersHtml,
    'extraTopHtml' => $extraTopHtml,
    'extraColumns' => $extraColumns,
    'canCreate' => Auth::can('projects.create'),
], 'layout', 'projects');
