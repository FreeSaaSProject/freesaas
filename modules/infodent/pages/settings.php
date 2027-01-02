<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        InfodentConfig::saveFromPost($_POST);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'settings' => InfodentConfig::formValues(),
                'setup' => InfodentConfig::agentSetup(),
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

$cfg = InfodentConfig::formValues();
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'settings' => $cfg,
        'setup' => InfodentConfig::agentSetup(),
    ]);
    return;
}

View::render('settings', [
    'title' => t('infodent.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('infodent.menu.status'), 'href' => '/infodent'],
        ['label' => t('infodent.menu.settings'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'cfg' => $cfg,
], 'layout', 'infodent');
