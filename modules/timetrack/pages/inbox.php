<?php
declare(strict_types=1);

$viewerId = Auth::userId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::can('timetrack.edit_own')) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error(403, 'forbidden', t('timetrack.err.forbidden'));
            return;
        }
        flash_set('error', t('timetrack.err.forbidden'));
        redirect('/timetrack/inbox');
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
    $action = strtolower(trim((string)($in['action'] ?? 'bind_chat')));
    $chatId = max(0, (int)($in['chat_id'] ?? 0));
    $chat = TimetrackRepository::findChat($chatId);

    if ($chat !== null && ((int)$chat['USER_ID'] === $viewerId || Auth::can('timetrack.edit_others'))) {
        if ($action === 'exclude_chat') {
            TimetrackRepository::setChatExcluded($chatId, true);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'chat_id' => $chatId, 'excluded' => true]);
                return;
            }
            flash_set('ok', t('timetrack.flash.excluded'));
            redirect('/timetrack/inbox');
            return;
        }
        $projectId = max(0, (int)($in['project_id'] ?? 0));
        if ($projectId > 0) {
            try {
                TimetrackClassifier::bindChat($chatId, $projectId, '', AgentHttp::wantsJson() ? 'mcp' : 'manual');
                $ruleSaved = false;
                $ws = trim((string)($chat['WORKSPACE_PATH'] ?? ''));
                if (!empty($in['save_folder_rule']) && $ws !== '') {
                    $rules = TimetrackConfig::getProjectFolderRules($projectId);
                    $rules[] = $ws;
                    TimetrackConfig::saveProjectFolderRules($projectId, $rules);
                    $ruleSaved = true;
                }
                if (AgentHttp::wantsJson()) {
                    AgentHttp::emit(['ok' => true, 'chat_id' => $chatId, 'project_id' => $projectId, 'folder_rule_saved' => $ruleSaved]);
                    return;
                }
                if (!empty($in['save_folder_rule']) && !$ruleSaved) {
                    flash_set('ok', t('timetrack.flash.bound_no_workspace'));
                } else {
                    flash_set('ok', t('timetrack.flash.bound'));
                }
                redirect('/timetrack/inbox');
                return;
            } catch (Throwable $e) {
                if (AgentHttp::wantsJson()) {
                    AgentHttp::error(500, 'bind_failed', $e->getMessage());
                    return;
                }
                flash_set('error', $e->getMessage());
                redirect('/timetrack/inbox');
                return;
            }
        }
    }
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(400, 'invalid_action', t('timetrack.err.not_found'));
        return;
    }
    redirect('/timetrack/inbox');
    return;
}

$chats = TimetrackRepository::listChats(['inbox_only' => true, 'limit' => 100], $viewerId);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'chats' => $chats]);
    return;
}

$projectsRes = ProjectsRepository::listProjects(['status' => 'active', 'limit' => 200], $viewerId, Auth::can('projects.view_all'));

View::render('inbox', [
    'title' => t('timetrack.title.inbox'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('timetrack.menu.inbox'), 'current' => true],
    ]),
    'chats' => $chats,
    'projects' => $projectsRes['rows'],
    'canEdit' => Auth::can('timetrack.edit_own'),
], 'layout', 'timetrack');
