<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$viewerId = Auth::userId();
$hasViewAll = Auth::can('projects.view_all');

$project = ProjectsRepository::find($id);
if ($project === null) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('projects.err.not_found'), 404, ['code' => 'not_found']);
        return;
    }
    flash_set('error', t('projects.err.not_found'));
    redirect('/projects');
    return;
}

if (!ProjectsRepository::canUserAccess($project, $viewerId, $hasViewAll)) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('projects.err.forbidden'), 403, ['code' => 'forbidden']);
        return;
    }
    flash_set('error', t('projects.err.forbidden'));
    redirect('/projects');
    return;
}

$members = ProjectMembersRepository::listForProject($id, true);
$staffIds = [];
if ((int)($project['MANAGER_USER_ID'] ?? 0) > 0) {
    $staffIds[] = (int)$project['MANAGER_USER_ID'];
}
foreach ($members as $m) {
    if ((int)($m['USER_ID'] ?? 0) > 0) {
        $staffIds[] = (int)$m['USER_ID'];
    }
}
$staffNames = UsersRepository::staffNamesIncluding($staffIds);
$aiNames = ProjectMembersRepository::listAiEmployees();

$sectionsPayload = EventBus::emit('projects.card.sections', [
    'project' => $project,
    'viewer_id' => $viewerId,
    'sections' => [],
    'json_sections' => [],
]);
$sections = is_array($sectionsPayload['sections'] ?? null) ? $sectionsPayload['sections'] : [];

$linkTypes = ProjectLinksRegistry::types(true);
$rawLinks = ProjectLinksRepository::listForProject($id);
$linkedGroups = ProjectLinksRegistry::resolveGrouped($rawLinks, $linkTypes);
$ticketSummary = ProjectTickets::summary($rawLinks);

if (AgentHttp::wantsJson()) {
    $mOut = [];
    foreach ($members as $m) {
        $uid = (int)$m['USER_ID'];
        $aid = (int)$m['AI_EMPLOYEE_ID'];
        $mOut[] = [
            'id' => (int)$m['ID'],
            'user_id' => $uid,
            'user_name' => $uid > 0 ? ($staffNames[$uid] ?? ('#' . $uid)) : null,
            'ai_employee_id' => $aid,
            'ai_employee_name' => $aid > 0 ? ($aiNames[$aid] ?? ('#' . $aid)) : null,
            'role' => (string)$m['ROLE'],
            'status' => (string)$m['STATUS'],
            'started_at' => (string)$m['STARTED_AT'],
        ];
    }
    AgentHttp::emit([
        'ok' => true,
        'project' => ProjectsRepository::toCompactJson($project),
        'description' => (string)($project['DESCRIPTION'] ?? ''),
        'members' => $mOut,
        'links' => $linkedGroups,
        'tickets_summary' => $ticketSummary,
        'extensions' => is_array($sectionsPayload['json_sections'] ?? null) ? $sectionsPayload['json_sections'] : [],
    ]);
    return;
}

$mailComposeHref = '';
if (class_exists('MailCrmBridge', false) && MailCrmBridge::canCompose()) {
    $mailComposeHref = MailCrmBridge::composeUrl([
        'subject' => (string)($project['NAME'] ?? ''),
        'project_id' => $id,
        'ret' => '/projects/' . $id,
    ]);
}

View::render('view', [
    'title' => (string)$project['NAME'],
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('projects.menu.list'), 'href' => '/projects'],
        ['label' => (string)$project['NAME'], 'current' => true],
    ]),
    'project' => $project,
    'members' => $members,
    'staffNames' => $staffNames,
    'aiNames' => $aiNames,
    'linkTypes' => $linkTypes,
    'linkedGroups' => $linkedGroups,
    'ticketSummary' => $ticketSummary,
    'sections' => $sections,
    'mailComposeHref' => $mailComposeHref,
    'canEdit' => Auth::can('projects.edit'),
    'canManageMembers' => Auth::can('projects.manage_members'),
], 'layout', 'projects');
