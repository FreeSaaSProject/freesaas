<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'register_hooks') {
            $hooks = SqnsHooks::register();
            if (empty($hooks['ok'])) {
                throw new RuntimeException((string)($hooks['error'] ?? 'hook register failed'));
            }
            $message = (string)($hooks['message'] ?? t('sqns.settings.hooks_ok'));
            if ($wantsJson) {
                AgentHttp::emit([
                    'ok' => true,
                    'hooks' => $hooks,
                    'settings' => SqnsConfig::formValues(),
                    'setup' => SqnsConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            SqnsConfig::saveFromPost($_POST);
            if ($wantsJson) {
                AgentHttp::emit([
                    'ok' => true,
                    'settings' => SqnsConfig::formValues(),
                    'setup' => SqnsConfig::agentSetup(),
                ]);
                return;
            }
            $message = t('core.common.saved');
        }
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        $error = $e->getMessage();
    }
}

$cfg = SqnsConfig::formValues();
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'settings' => $cfg,
        'setup' => SqnsConfig::agentSetup(),
    ]);
    return;
}

View::render('settings', [
    'title' => t('sqns.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('sqns.menu.status'), 'href' => '/sqns'],
        ['label' => t('sqns.menu.settings'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'cfg' => $cfg,
], 'layout', 'sqns');
