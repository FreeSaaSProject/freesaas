<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $res = FundsAgentOps::settingsSave($wantsJson ? AgentOps::requestInput() : $_POST);
    if ($wantsJson) {
        AgentHttp::emit($res, (int)($res['http'] ?? 200));
        return;
    }
    if (!empty($res['ok'])) {
        flash_set('ok', t('core.common.saved'));
        redirect('/funds/settings');
        return;
    }
    $error = (string)($res['error'] ?? '');
}

$data = FundsAgentOps::settingsGet();
if ($wantsJson) {
    AgentHttp::emit($data);
    return;
}

View::render('settings', [
    'title' => t('funds.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('funds.menu.list'), 'href' => '/funds'],
        ['label' => t('funds.menu.settings'), 'current' => true],
    ]),
    'values' => $data['settings'],
    'error' => $error,
], 'layout', 'funds');
