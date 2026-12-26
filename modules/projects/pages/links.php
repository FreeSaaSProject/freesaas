<?php
declare(strict_types=1);

$projectId = (int)(Router::param('id') ?? 0);
$viewerId = Auth::userId();
$hasViewAll = Auth::can('projects.view_all');

$project = ProjectsRepository::find($projectId);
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

$in = AgentHttp::wantsJson() ? AgentOps::requestInput() : $_POST;
$action = strtolower(trim((string)($in['action'] ?? 'attach')));

if ($action === 'detach') {
    $linkId = (int)($in['link_id'] ?? 0);
    $ok = ProjectLinksRepository::detach($projectId, $linkId);
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit(['ok' => $ok, 'detached_link_id' => $linkId]);
        return;
    }
    flash_set($ok ? 'ok' : 'error', $ok ? t('projects.flash.link_detached') : t('projects.err.link_invalid'));
    redirect('/projects/' . $projectId);
    return;
}

$entityType = ProjectLinksRepository::normalizeType((string)($in['entity_type'] ?? ''));
$entityId = (int)($in['entity_id'] ?? 0);
$note = trim((string)($in['note'] ?? ''));

$types = ProjectLinksRegistry::types(true);
if ($entityType === '' || !isset($types[$entityType]) || $entityId <= 0) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('projects.err.link_invalid'), 400, ['code' => 'link_invalid']);
        return;
    }
    flash_set('error', t('projects.err.link_invalid'));
    redirect('/projects/' . $projectId);
    return;
}

$attachErr = ProjectLinksRegistry::validateAttach($entityType, $entityId, $types);
if ($attachErr !== null) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error($attachErr, 400, ['code' => 'link_invalid']);
        return;
    }
    flash_set('error', $attachErr);
    redirect('/projects/' . $projectId);
    return;
}

try {
    $linkId = ProjectLinksRepository::attach($projectId, $entityType, $entityId, $viewerId, $note);
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit([
            'ok' => true,
            'link_id' => $linkId,
            'project_id' => $projectId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
        ]);
        return;
    }
    flash_set('ok', t('projects.flash.link_attached'));
} catch (Throwable $e) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error($e->getMessage(), 400, ['code' => 'link_failed']);
        return;
    }
    flash_set('error', $e->getMessage());
}
redirect('/projects/' . $projectId);
