<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$showDisabled = in_array(strtolower(trim((string)($_GET['show_disabled'] ?? ''))), ['1', 'true', 'yes', 'on'], true);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $action = (string)($_POST['action'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        $out = ['ok' => true, 'action' => $action, 'id' => $id];
        if ($action === 'set_enabled') {
            $on = in_array(strtolower(trim((string)($_POST['enabled'] ?? ''))), ['1', 'true', 'yes', 'on'], true);
            CrmPipelinesRepository::setEnabled($id, $on);
            $out['enabled'] = $on ? 1 : 0;
            $message = $on ? t('crm.flash.pipeline_enabled') : t('crm.flash.pipeline_disabled');
        } elseif ($action === 'delete') {
            if (!Auth::can('crm.delete') && !Auth::can('crm.pipelines')) {
                throw new RuntimeException(t('core.common.forbidden'));
            }
            CrmPipelinesRepository::deletePipeline($id);
            $out['deleted'] = true;
            $message = t('crm.flash.deleted');
        } else {
            throw new InvalidArgumentException(t('crm.err.unknown_action'));
        }
        if ($wantsJson) {
            AgentHttp::emit($out);
            return;
        }
        flash_set('ok', $message);
        $redir = '/crm/pipelines';
        if ($showDisabled) {
            $redir .= '?show_disabled=1';
        }
        redirect($redir);
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        flash_set('warn', $e->getMessage());
        redirect('/crm/pipelines' . ($showDisabled ? '?show_disabled=1' : ''));
    }
}

$pipelines = CrmPipelinesRepository::listPipelines(false);
$dealCounts = CrmDealsRepository::dealCountsByPipeline();
$withStages = [];
$disabledCount = 0;
foreach ($pipelines as $p) {
    $pid = (int)$p['id'];
    $p['stages'] = CrmPipelinesRepository::listStages($pid, false);
    $p['deals_count'] = (int)($dealCounts[$pid] ?? 0);
    if (empty($p['enabled'])) {
        $disabledCount++;
        if (!$showDisabled && !$wantsJson) {
            continue;
        }
    }
    $withStages[] = $p;
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'items' => $withStages,
        'show_disabled' => $showDisabled ? 1 : 0,
        'disabled_count' => $disabledCount,
    ]);
    return;
}

View::render('pipelines_list', [
    'title' => t('crm.pipelines.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('crm.pipelines.title'), 'current' => true],
    ]),
    'items' => $withStages,
    'canEdit' => Auth::can('crm.pipelines'),
    'showDisabled' => $showDisabled,
    'disabledCount' => $disabledCount,
    'enabledCount' => CrmPipelinesRepository::enabledCount(),
], 'layout', 'crm');
