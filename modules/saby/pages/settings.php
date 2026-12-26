<?php
declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $input = AgentHttp::wantsJson() ? AgentHttp::jsonBody() : $_POST;
    $action = (string)($input['action'] ?? 'save');
    if ($action === 'save') {
        SabyConfig::save($input);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit([
                'saved' => true,
                'settings' => SabyConfig::forView(),
                'counts' => SabyItemsRepository::counts(),
            ]);
            return;
        }
        flash_set('ok', t('saby.settings.saved'));
        redirect('/saby/settings');
    }
    if (AgentHttp::wantsJson()) {
        AgentHttp::error('Unknown action: ' . $action, 400, ['code' => 'unknown_action']);
        return;
    }
    redirect('/saby/settings');
}

$cfg = SabyConfig::forView();
$counts = SabyItemsRepository::counts();
$statuses = NewsStatusesRepository::listAll();

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'configured' => SabyConfig::isConfigured(),
        'settings' => $cfg,
        'counts' => $counts,
    ]);
    return;
}

View::render('settings', [
    'title' => t('saby.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('saby.menu.settings'), 'current' => true],
    ]),
    'cfg' => $cfg,
    'configured' => SabyConfig::isConfigured(),
    'counts' => $counts,
    'statuses' => $statuses,
], 'layout', 'saby');
