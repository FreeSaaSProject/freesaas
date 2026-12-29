<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!array_key_exists('crm_flags_form', $_POST)) {
            throw new InvalidArgumentException(t('crm.err.unknown_action'));
        }
        CrmDesk::saveFromPost($_POST);
        $message = t('core.common.saved');
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'saved' => true] + CrmDesk::settingsSnapshot());
            return;
        }
        flash_set('ok', $message);
        redirect('/crm/settings');
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        $error = $e->getMessage();
    }
}

$snap = CrmDesk::settingsSnapshot();
$flags = $snap['flags'];
$defaultView = $snap['default_view'];
$flash = flash_take();
if ($flash !== null && $message === '' && $error === '') {
    $message = (string)$flash['message'];
}

$kanbanPipelines = [];
if (CrmPipelinesRepository::tableReady()) {
    foreach (CrmPipelinesRepository::listPipelines(false) as $pipe) {
        $pipe['stages'] = CrmPipelinesRepository::listStages((int)$pipe['id'], true);
        $kanbanPipelines[] = $pipe;
    }
}

if ($wantsJson) {
    AgentHttp::emit(['ok' => true] + $snap);
    return;
}

View::render('settings', [
    'title' => t('crm.menu.settings'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('crm.deals.title'), 'href' => '/crm/deals'],
        ['label' => t('crm.menu.settings'), 'current' => true],
    ]),
    'flags' => $flags,
    'defaultView' => $defaultView,
    'kanbanHideEmpty' => !empty($snap['kanban_hide_empty']),
    'kanbanHideStages' => $snap['kanban_hide_stages'],
    'noActSkipStages' => $snap['no_act_skip_stages'],
    'kanbanPipelines' => $kanbanPipelines,
    'message' => $message,
    'error' => $error,
], 'layout', 'crm');
