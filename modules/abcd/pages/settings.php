<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if ($isPost) {
    $in = $_POST;
    if ($in === []) {
        $body = json_decode(request_raw_body(), true);
        $in = is_array($body) ? $body : [];
    }
    try {
        AbcdConfig::saveFromPost($in);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'settings' => AbcdConfig::formValues()]);
            return;
        }
        flash_set('ok', t('abcd.settings.saved'));
        redirect('/abcd/settings');
        return;
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        flash_set('warn', $e->getMessage());
        redirect('/abcd/settings');
        return;
    }
}

$settings = AbcdConfig::formValues();
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'settings' => $settings]);
    return;
}

View::render('settings', [
    'title' => t('abcd.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('abcd.menu.matrix'), 'href' => '/abcd'],
        ['label' => t('abcd.settings.title'), 'current' => true],
    ]),
    'flash' => flash_take(),
    'settings' => $settings,
], 'layout', 'abcd');
