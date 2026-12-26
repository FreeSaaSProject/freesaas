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
if (ProjectsRepository::isPersonal($project) || !ProjectsRepository::canUserAccess($project, $viewerId, $hasViewAll)) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('projects.err.forbidden'), 403, ['code' => 'forbidden']);
        return;
    }
    flash_set('error', t('projects.err.forbidden'));
    redirect('/projects');
    return;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::can('projects.manage_members')) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error(t('projects.err.forbidden'), 403, ['code' => 'forbidden']);
            return;
        }
        flash_set('error', t('projects.err.forbidden'));
        redirect('/projects/' . $id . '/members');
        return;
    }
    $in = $_POST;
    if (AgentHttp::wantsJson() && empty($in)) {
        $raw = file_get_contents('php://input');
        $dec = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($dec)) {
            $in = $dec;
        }
    }
    $action = strtolower(trim((string)($in['action'] ?? 'save')));
    try {
        if ($action === 'remove') {
            $memberId = max(0, (int)($in['member_id'] ?? 0));
            ProjectMembersRepository::endMembership($id, $memberId);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'ended_member_id' => $memberId]);
                return;
            }
            flash_set('ok', t('projects.flash.member_ended'));
            redirect('/projects/' . $id . '/members');
            return;
        }
        $userId = max(0, (int)($in['user_id'] ?? 0));
        $aiId = max(0, (int)($in['ai_employee_id'] ?? 0));
        $role = (string)($in['role'] ?? 'member');
        $mid = ProjectMembersRepository::saveMember($id, $userId, $aiId, $role, $viewerId);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'member_id' => $mid]);
            return;
        }
        flash_set('ok', t('projects.flash.member_saved'));
        redirect('/projects/' . $id . '/members');
        return;
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if (AgentHttp::wantsJson()) {
            AgentHttp::error($error, 400, ['code' => 'validation_error']);
            return;
        }
    }
}

$allMembers = ProjectMembersRepository::listForProject($id, false);
$staffIds = [];
foreach ($allMembers as $m) {
    if ((int)$m['USER_ID'] > 0) {
        $staffIds[] = (int)$m['USER_ID'];
    }
}
$staff = UsersRepository::listEnabledStaff();
$staffNames = UsersRepository::staffNamesIncluding($staffIds);
$aiNames = ProjectMembersRepository::listAiEmployees();

if (AgentHttp::wantsJson()) {
    $items = [];
    foreach ($allMembers as $m) {
        $uid = (int)$m['USER_ID'];
        $aid = (int)$m['AI_EMPLOYEE_ID'];
        $items[] = [
            'id' => (int)$m['ID'],
            'user_id' => $uid,
            'user_name' => $uid > 0 ? ($staffNames[$uid] ?? ('#' . $uid)) : null,
            'ai_employee_id' => $aid,
            'ai_employee_name' => $aid > 0 ? ($aiNames[$aid] ?? ('#' . $aid)) : null,
            'role' => (string)$m['ROLE'],
            'status' => (string)$m['STATUS'],
            'started_at' => (string)$m['STARTED_AT'],
            'ended_at' => $m['ENDED_AT'] ?? null,
        ];
    }
    AgentHttp::emit(['ok' => true, 'project_id' => $id, 'members' => $items]);
    return;
}

$activeMembers = [];
$endedMembers = [];
foreach ($allMembers as $m) {
    if ((string)$m['STATUS'] === 'active') {
        $activeMembers[] = $m;
    } else {
        $endedMembers[] = $m;
    }
}

View::render('members', [
    'title' => t('projects.title.members') . ': ' . (string)$project['NAME'],
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('projects.menu.list'), 'href' => '/projects'],
        ['label' => (string)$project['NAME'], 'href' => '/projects/' . $id],
        ['label' => t('projects.title.members'), 'current' => true],
    ]),
    'project' => $project,
    'activeMembers' => $activeMembers,
    'endedMembers' => $endedMembers,
    'staff' => $staff,
    'staffNames' => $staffNames,
    'aiNames' => $aiNames,
    'canManage' => Auth::can('projects.manage_members'),
    'error' => $error,
], 'layout', 'projects');
