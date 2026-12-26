<?php
declare(strict_types=1);

$pid = (int)(Router::param('id') ?? 0);
$viewerId = Auth::userId();
$project = ProjectsRepository::find($pid);
if ($project === null || !ProjectsRepository::canUserAccess($project, $viewerId, Auth::can('projects.view_all'))) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('projects.err.not_found'), 404, ['code' => 'not_found']);
        return;
    }
    flash_set('error', t('projects.err.not_found'));
    redirect('/timetrack');
    return;
}

$dateFrom = trim((string)($_GET['date_from'] ?? gmdate('Y-m-d', time() - 30 * 86400)));
$dateTo = trim((string)($_GET['date_to'] ?? gmdate('Y-m-d')));

$sum = TimetrackRepository::summary([
    'project_id' => $pid,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'group_by' => 'project_user',
], $viewerId);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'project' => ProjectsRepository::toCompactJson($project),
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'totals' => $sum['totals'],
        'by_user' => $sum['groups'],
    ]);
    return;
}

$staffIds = [];
foreach ($sum['groups'] as $g) {
    if ((int)$g['g2'] > 0) {
        $staffIds[] = (int)$g['g2'];
    }
}
$staffNames = UsersRepository::staffNamesIncluding($staffIds);

View::render('project', [
    'title' => t('timetrack.title.project') . ': ' . (string)$project['NAME'],
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('timetrack.menu.summary'), 'href' => '/timetrack'],
        ['label' => (string)$project['NAME'], 'current' => true],
    ]),
    'project' => $project,
    'dateFrom' => $dateFrom,
    'dateTo' => $dateTo,
    'totals' => $sum['totals'],
    'groups' => $sum['groups'],
    'staffNames' => $staffNames,
], 'layout', 'timetrack');
