<?php
declare(strict_types=1);
$message = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        SmsConfig::saveFromPost($_POST);
        $message = t('sms.settings.saved');
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
$cfg = SmsConfig::formValues();
$providers = SmsProviders::all();
if (AgentHttp::wantsJson()) {
    if ($error !== '') {
        AgentHttp::error($error, 400);
    }
    AgentHttp::emit(['ok' => true, 'settings' => $cfg, 'message' => $message]);
}
View::render('settings', [
    'title' => t('sms.settings.title'),
    'cfg' => $cfg,
    'providers' => $providers,
    'message' => $message,
    'error' => $error,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('sms.menu.settings'), 'current' => true],
    ]),
], 'layout', 'sms');
