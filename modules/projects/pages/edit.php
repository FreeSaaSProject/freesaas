<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$isEdit = $id > 0;
$viewerId = Auth::userId();
$hasViewAll = Auth::can('projects.view_all');

$project = null;
if ($isEdit) {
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
    if ($isEdit && $action === 'archive') {
        if (!Auth::can('projects.archive')) {
            if (AgentHttp::wantsJson()) {
                AgentHttp::error(t('projects.err.forbidden'), 403, ['code' => 'forbidden']);
                return;
            }
            flash_set('error', t('projects.err.forbidden'));
            redirect('/projects/' . $id);
            return;
        }
        ProjectsRepository::archive($id, $viewerId);
        if (AgentHttp::wantsJson()) {
            $fresh = ProjectsRepository::find($id);
            AgentHttp::emit(['ok' => true, 'project' => $fresh !== null ? ProjectsRepository::toCompactJson($fresh) : null]);
            return;
        }
        flash_set('ok', t('projects.flash.archived'));
        redirect('/projects/' . $id);
        return;
    }

    try {
        if ($isEdit) {
            $patch = [];
            foreach (['name', 'code', 'aliases', 'description', 'status', 'manager_user_id', 'start_date', 'planned_end_date', 'actual_end_date', 'instructions', 'memory_isolated'] as $k) {
                if (array_key_exists($k, $in)) {
                    $patch[$k] = $in[$k];
                }
            }
            ProjectsRepository::update($id, $patch, $viewerId);
            if (AgentHttp::wantsJson()) {
                $fresh = ProjectsRepository::find($id);
                AgentHttp::emit(['ok' => true, 'project' => $fresh !== null ? ProjectsRepository::toCompactJson($fresh) : null]);
                return;
            }
            flash_set('ok', t('projects.flash.updated'));
            redirect('/projects/' . $id);
            return;
        } else {
            $newId = ProjectsRepository::create($in, $viewerId);
            if (AgentHttp::wantsJson()) {
                $fresh = ProjectsRepository::find($newId);
                AgentHttp::emit(['ok' => true, 'id' => $newId, 'project' => $fresh !== null ? ProjectsRepository::toCompactJson($fresh) : null], 201);
                return;
            }
            flash_set('ok', t('projects.flash.created'));
            redirect('/projects/' . $newId);
            return;
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if (AgentHttp::wantsJson()) {
            AgentHttp::error($error, 400, ['code' => 'validation_error']);
            return;
        }
    }
}

$staff = UsersRepository::listEnabledStaff();

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'project' => $project !== null ? ProjectsRepository::toCompactJson($project) : null,
        'instructions' => (string)($project['INSTRUCTIONS'] ?? ''),
        'memory_isolated' => !empty($project['MEMORY_ISOLATED']),
        'statuses' => ProjectsRepository::STATUSES,
    ]);
    return;
}

$title = $isEdit ? t('projects.title.edit') : t('projects.title.new');
$crumbs = [
    ['label' => t('projects.menu.list'), 'href' => '/projects'],
];
if ($isEdit && $project !== null) {
    $crumbs[] = ['label' => (string)$project['NAME'], 'href' => '/projects/' . $id];
}
$crumbs[] = ['label' => $title, 'current' => true];

View::render('edit', [
    'title' => $title,
    'breadcrumbs' => Breadcrumbs::withHome($crumbs),
    'isEdit' => $isEdit,
    'project' => $project,
    'staff' => $staff,
    'error' => $error,
    'canArchive' => $isEdit && Auth::can('projects.archive') && (string)($project['STATUS'] ?? '') !== 'archived',
], 'layout', 'projects');
