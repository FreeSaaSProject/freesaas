<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        ArchimedConfig::saveFromPost($_POST);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'settings' => ArchimedConfig::formValues(),
                'setup' => ArchimedConfig::agentSetup(),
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

$cfg = ArchimedConfig::formValues();
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'settings' => $cfg,
        'setup' => ArchimedConfig::agentSetup(),
    ]);
    return;
}

View::render('settings', [
    'title' => t('archimed.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('archimed.menu.status'), 'href' => '/archimed'],
        ['label' => t('archimed.menu.settings'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'cfg' => $cfg,
], 'layout', 'archimed');
