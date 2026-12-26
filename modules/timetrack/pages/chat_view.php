<?php
declare(strict_types=1);

$cid = (int)(Router::param('id') ?? 0);
$viewerId = Auth::userId();
$chat = TimetrackRepository::findChat($cid);
if ($chat === null) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('timetrack.err.not_found'), 404, ['code' => 'not_found']);
        return;
    }
    flash_set('error', t('timetrack.err.not_found'));
    redirect('/timetrack/chats');
    return;
}
if ((int)$chat['USER_ID'] !== $viewerId && !Auth::can('timetrack.view_all') && !Auth::can('timetrack.view_project')) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('timetrack.err.forbidden'), 403, ['code' => 'forbidden']);
        return;
    }
    flash_set('error', t('timetrack.err.forbidden'));
    redirect('/timetrack/chats');
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::can('timetrack.edit_own') || ((int)$chat['USER_ID'] !== $viewerId && !Auth::can('timetrack.edit_others'))) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error(t('timetrack.err.forbidden'), 403, ['code' => 'forbidden']);
            return;
        }
        flash_set('error', t('timetrack.err.forbidden'));
        redirect('/timetrack/chats/' . $cid);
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
    $action = strtolower(trim((string)($in['action'] ?? 'bind')));
    if ($action === 'exclude') {
        TimetrackRepository::setChatExcluded($cid, (int)$chat['EXCLUDED'] !== 1);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'chat' => TimetrackRepository::findChat($cid)]);
            return;
        }
        flash_set('ok', t('timetrack.flash.excluded'));
        redirect('/timetrack/chats/' . $cid);
        return;
    }
    $projectId = max(0, (int)($in['project_id'] ?? 0));
    $workTitle = trim((string)($in['work_title'] ?? ''));
    if ($projectId > 0) {
        TimetrackClassifier::bindChat($cid, $projectId, $workTitle, AgentHttp::wantsJson() ? 'mcp' : 'manual');
    }
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit(['ok' => true, 'chat' => TimetrackRepository::findChat($cid)]);
        return;
    }
    flash_set('ok', t('timetrack.flash.bound'));
    redirect('/timetrack/chats/' . $cid);
    return;
}

$stmt = Database::pdo()->prepare('SELECT * FROM base_timetrack_entries WHERE CHAT_ID = ? ORDER BY STARTED_TS ASC, ID ASC');
$stmt->execute([$cid]);
$entries = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'chat' => $chat, 'entries' => $entries]);
    return;
}

$projectsRes = ProjectsRepository::listProjects(['status' => 'active', 'limit' => 200], $viewerId, Auth::can('projects.view_all'));

View::render('chat_view', [
    'title' => t('timetrack.title.chat_view'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('timetrack.menu.chats'), 'href' => '/timetrack/chats'],
        ['label' => (string)($chat['CURRENT_TITLE'] ?: $chat['EXTERNAL_CHAT_ID']), 'current' => true],
    ]),
    'chat' => $chat,
    'entries' => $entries,
    'projects' => $projectsRes['rows'],
    'canEdit' => Auth::can('timetrack.edit_own') && ((int)$chat['USER_ID'] === $viewerId || Auth::can('timetrack.edit_others')),
], 'layout', 'timetrack');
