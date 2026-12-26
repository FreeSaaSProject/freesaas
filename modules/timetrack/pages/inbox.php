<?php
declare(strict_types=1);

$viewerId = Auth::userId();
$path = '/timetrack/inbox';
$listId = 'timetrack_inbox';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::can('timetrack.edit_own')) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error(t('timetrack.err.forbidden'), 403, ['code' => 'forbidden']);
            return;
        }
        flash_set('error', t('timetrack.err.forbidden'));
        redirect($path);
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

    // Platform bulk bar (select-all + bind/exclude).
    if (BulkActions::tryHandle($listId, $path, [])) {
        return;
    }

    $action = strtolower(trim((string)($in['action'] ?? 'bind_chat')));

    // Agent/API bulk: chat_ids[] + project_id.
    if ($action === 'bulk_bind' || $action === 'bulk_exclude') {
        $chatIds = is_array($in['chat_ids'] ?? null) ? array_map('intval', $in['chat_ids']) : [];
        $projectId = max(0, (int)($in['project_id'] ?? 0));
        $affected = [];
        $skipped = [];
        foreach ($chatIds as $cid) {
            $cid = (int)$cid;
            $chat = TimetrackRepository::findChat($cid);
            if ($chat === null) {
                $skipped[] = ['id' => $cid, 'reason' => 'not_found'];
                continue;
            }
            if ((int)$chat['USER_ID'] !== $viewerId && !Auth::can('timetrack.edit_others')) {
                $skipped[] = ['id' => $cid, 'reason' => 'forbidden'];
                continue;
            }
            if ($action === 'bulk_exclude') {
                TimetrackRepository::setChatExcluded($cid, true);
                $affected[] = $cid;
                continue;
            }
            if ($projectId < 1) {
                $skipped[] = ['id' => $cid, 'reason' => 'project_required'];
                continue;
            }
            try {
                TimetrackClassifier::bindChat($cid, $projectId, '', AgentHttp::wantsJson() ? 'mcp' : 'manual');
                $affected[] = $cid;
            } catch (Throwable $e) {
                $skipped[] = ['id' => $cid, 'reason' => $e->getMessage()];
            }
        }
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'action' => $action, 'affected_chat_ids' => $affected, 'skipped' => $skipped]);
            return;
        }
        flash_set('ok', $action === 'bulk_exclude' ? t('timetrack.flash.excluded') : t('timetrack.flash.bound'));
        redirect($path);
        return;
    }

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
            redirect($path);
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
                redirect($path);
                return;
            } catch (Throwable $e) {
                if (AgentHttp::wantsJson()) {
                    AgentHttp::error($e->getMessage(), 500, ['code' => 'bind_failed']);
                    return;
                }
                flash_set('error', $e->getMessage());
                redirect($path);
                return;
            }
        }
    }
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('timetrack.err.not_found'), 400, ['code' => 'invalid_action']);
        return;
    }
    redirect($path);
    return;
}

$chats = TimetrackRepository::listChats(['inbox_only' => true, 'limit' => 1000], $viewerId);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'chats' => $chats, 'total' => count($chats)]);
    return;
}

$projectsRes = ProjectsRepository::listProjects(['status' => 'active', 'limit' => 200], $viewerId, Auth::can('projects.view_all'));
$bulkFlash = BulkActions::consumeFlash();

View::render('inbox', [
    'title' => t('timetrack.title.inbox'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('timetrack.menu.inbox'), 'current' => true],
    ]),
    'path' => $path,
    'listId' => $listId,
    'chats' => $chats,
    'projects' => $projectsRes['rows'],
    'canEdit' => Auth::can('timetrack.edit_own'),
    'bulkFlash' => $bulkFlash,
], 'layout', 'timetrack');
