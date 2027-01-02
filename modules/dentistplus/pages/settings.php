<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        DentistPlusConfig::saveFromPost($_POST);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'settings' => DentistPlusConfig::formValues(),
                'setup' => DentistPlusConfig::agentSetup(),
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

$cfg = DentistPlusConfig::formValues();
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'settings' => $cfg,
        'setup' => DentistPlusConfig::agentSetup(),
    ]);
    return;
}

View::render('settings', [
    'title' => t('dentistplus.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('dentistplus.menu.status'), 'href' => '/dentistplus'],
        ['label' => t('dentistplus.menu.settings'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'cfg' => $cfg,
], 'layout', 'dentistplus');
