<?php
declare(strict_types=1);

$viewerId = Auth::userId();
$hasViewAll = Auth::can('projects.view_all');
$in = AgentHttp::wantsJson() ? AgentOps::requestInput() : $_POST;

$action = strtolower(trim((string)($in['action'] ?? 'attach')));
$projectId = (int)($in['project_id'] ?? 0);
$entityType = ProjectLinksRepository::normalizeType((string)($in['entity_type'] ?? ''));
$entityId = (int)($in['entity_id'] ?? 0);
$returnTo = trim((string)($in['return_to'] ?? ''));
// Safe local-path redirect only
if ($returnTo === '' || $returnTo[0] !== '/' || strpos($returnTo, '//') === 0) {
    $returnTo = $projectId > 0 ? ('/projects/' . $projectId) : '/projects';
}

$project = $projectId > 0 ? ProjectsRepository::find($projectId) : null;
if ($project === null || !ProjectsRepository::canUserAccess($project, $viewerId, $hasViewAll)) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('projects.err.forbidden'), 403, ['code' => 'forbidden']);
        return;
    }
    flash_set('error', t('projects.err.forbidden'));
    redirect($returnTo);
    return;
}

if ($action === 'detach') {
    $linkId = (int)($in['link_id'] ?? 0);
    $ok = ProjectLinksRepository::detach($projectId, $linkId);
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit(['ok' => $ok, 'detached_link_id' => $linkId]);
        return;
    }
    flash_set($ok ? 'ok' : 'error', $ok ? t('projects.flash.link_detached') : t('projects.err.link_invalid'));
    redirect($returnTo);
    return;
}

if ($entityType === '' || $entityId <= 0) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('projects.err.link_invalid'), 400, ['code' => 'link_invalid']);
        return;
    }
    flash_set('error', t('projects.err.link_invalid'));
    redirect($returnTo);
    return;
}

$attachErr = ProjectLinksRegistry::validateAttach($entityType, $entityId);
if ($attachErr !== null) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error($attachErr, 400, ['code' => 'link_invalid']);
        return;
    }
    flash_set('error', $attachErr);
    redirect($returnTo);
    return;
}

try {
    $linkId = ProjectLinksRepository::attach($projectId, $entityType, $entityId, $viewerId, trim((string)($in['note'] ?? '')));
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
redirect($returnTo);
