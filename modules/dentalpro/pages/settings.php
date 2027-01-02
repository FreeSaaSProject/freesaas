<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        DentalproConfig::saveFromPost($_POST);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'settings' => DentalproConfig::formValues(),
                'setup' => DentalproConfig::agentSetup(),
            ]);
            return;
        }
        $message = t('core.common.saved');
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        $error = $e->getMessage();
    }
}

$cfg = DentalproConfig::formValues();
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'settings' => $cfg,
        'setup' => DentalproConfig::agentSetup(),
    ]);
    return;
}

View::render('settings', [
    'title' => t('dentalpro.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('dentalpro.menu.status'), 'href' => '/dentalpro'],
        ['label' => t('dentalpro.menu.settings'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'cfg' => $cfg,
], 'layout', 'dentalpro');
