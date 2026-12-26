<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$isEdit = $id > 0;
$viewerId = Auth::userId();

$entry = null;
if ($isEdit) {
    $entry = TimetrackRepository::findEntry($id);
    if ($entry === null) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error(t('timetrack.err.not_found'), 404, ['code' => 'not_found']);
            return;
        }
        flash_set('error', t('timetrack.err.not_found'));
        redirect('/timetrack/entries');
        return;
    }
    if ((int)$entry['USER_ID'] !== $viewerId && !Auth::can('timetrack.edit_others')) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error(t('timetrack.err.forbidden'), 403, ['code' => 'forbidden']);
            return;
        }
        flash_set('error', t('timetrack.err.forbidden'));
        redirect('/timetrack/entries');
        return;
    }
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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
        if ($isEdit && $action === 'exclude') {
            TimetrackRepository::setEntryExcluded($id, true);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'id' => $id, 'excluded' => true]);
                return;
            }
            flash_set('ok', t('timetrack.flash.excluded'));
            redirect('/timetrack/entries');
            return;
        }
        if ($isEdit && $action === 'delete') {
            TimetrackRepository::deleteEntry($id);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'deleted_id' => $id]);
                return;
            }
            flash_set('ok', t('timetrack.flash.deleted'));
            redirect('/timetrack/entries');
            return;
        }
        if ($isEdit) {
            TimetrackRepository::updateEntry($id, $in);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'entry' => TimetrackRepository::findEntry($id)]);
                return;
            }
            flash_set('ok', t('timetrack.flash.saved'));
            redirect('/timetrack/entries');
            return;
        }
        $regMethod = AgentHttp::wantsJson() ? 'mcp' : 'manual';
        $newId = TimetrackRepository::createOrUpsertEntry($in, $viewerId, $regMethod);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'id' => $newId, 'entry' => TimetrackRepository::findEntry($newId)], 201);
            return;
        }
        flash_set('ok', t('timetrack.flash.saved'));
        redirect('/timetrack/entries');
        return;
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if (AgentHttp::wantsJson()) {
            AgentHttp::error($error, 400, ['code' => 'validation_error']);
            return;
        }
    }
}

$projectsRes = ProjectsRepository::listProjects(['status' => 'active', 'limit' => 200], $viewerId, Auth::can('projects.view_all'));

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'entry' => $entry,
        'actor_kinds' => ['human', 'agent', 'subagent'],
    ]);
    return;
}

$title = $isEdit ? t('timetrack.title.entry_edit') : t('timetrack.title.entry_new');
View::render('entry_edit', [
    'title' => $title,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('timetrack.menu.entries'), 'href' => '/timetrack/entries'],
        ['label' => $title, 'current' => true],
    ]),
    'isEdit' => $isEdit,
    'entry' => $entry,
    'projects' => $projectsRes['rows'],
    'error' => $error,
], 'layout', 'timetrack');
