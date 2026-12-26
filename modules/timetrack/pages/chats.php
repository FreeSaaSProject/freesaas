<?php
declare(strict_types=1);

$viewerId = Auth::userId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::can('timetrack.edit_own')) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error(t('timetrack.err.forbidden'), 403, ['code' => 'forbidden']);
            return;
        }
        flash_set('error', t('timetrack.err.forbidden'));
        redirect('/timetrack/chats');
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
    $chatIds = is_array($in['chat_ids'] ?? null) ? array_map('intval', $in['chat_ids']) : [];
    $projectId = max(0, (int)($in['project_id'] ?? 0));
    $workTitle = trim((string)($in['work_title'] ?? ''));
    $dryRun = !empty($in['dry_run']);

    $affected = [];
    foreach ($chatIds as $cid) {
        $chat = TimetrackRepository::findChat($cid);
        if ($chat === null) {
            continue;
        }
        if ((int)$chat['USER_ID'] !== $viewerId && !Auth::can('timetrack.edit_others')) {
            continue;
        }
        $affected[] = $cid;
        if (!$dryRun && $projectId > 0) {
            TimetrackClassifier::bindChat($cid, $projectId, $workTitle, AgentHttp::wantsJson() ? 'mcp' : 'manual');
        }
    }
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit(['ok' => true, 'dry_run' => $dryRun, 'affected_chat_ids' => $affected]);
        return;
    }
    flash_set('ok', t('timetrack.flash.bound'));
    redirect('/timetrack/chats');
    return;
}

$filters = [
    'project_id' => max(0, (int)($_GET['project_id'] ?? 0)),
    'user_id' => max(0, (int)($_GET['user_id'] ?? 0)),
    'q' => trim((string)($_GET['q'] ?? '')),
    'limit' => max(1, min(200, (int)($_GET['limit'] ?? 50))),
    'offset' => max(0, (int)($_GET['offset'] ?? 0)),
];
$rows = TimetrackRepository::listChats($filters, $viewerId);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'items' => $rows]);
    return;
}

$projectsRes = ProjectsRepository::listProjects(['status' => 'all', 'limit' => 200], $viewerId, Auth::can('projects.view_all'));
$projNames = [];
foreach ($projectsRes['rows'] as $pr) {
    $projNames[(int)$pr['ID']] = (string)$pr['NAME'];
}
$projectOptions = ProjectsRepository::filterOptions(
    TimetrackRepository::visibleChatProjectIds($viewerId),
    (int)$filters['project_id']
);

View::render('chats', [
    'title' => t('timetrack.title.chats'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('timetrack.menu.chats'), 'current' => true],
    ]),
    'filters' => $filters,
    'rows' => $rows,
    'projectOptions' => $projectOptions,
    'projNames' => $projNames,
], 'layout', 'timetrack');
