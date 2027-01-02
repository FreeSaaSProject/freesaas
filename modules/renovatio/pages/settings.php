<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        RenovatioConfig::saveFromPost($_POST);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'settings' => RenovatioConfig::formValues(),
                'setup' => RenovatioConfig::agentSetup(),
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

$cfg = RenovatioConfig::formValues();
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'settings' => $cfg,
        'setup' => RenovatioConfig::agentSetup(),
    ]);
    return;
}

View::render('settings', [
    'title' => t('renovatio.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('renovatio.menu.status'), 'href' => '/renovatio'],
        ['label' => t('renovatio.menu.settings'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'cfg' => $cfg,
], 'layout', 'renovatio');
