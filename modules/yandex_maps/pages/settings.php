<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = AgentHttp::wantsJson() ? AgentHttp::jsonBody() : $_POST;
    YandexMapsConfig::save($in);
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit(['ok' => true, 'config' => YandexMapsConfig::maskedSummary()]);
    }
    flash_set('ok', t('yandex_maps.settings.saved'));
    redirect('/yandex-maps/settings');
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'config' => YandexMapsConfig::maskedSummary()]);
}

View::render('settings', [
    'title' => t('yandex_maps.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('yandex_maps.menu.status'), 'href' => '/yandex-maps'],
        ['label' => t('yandex_maps.menu.settings'), 'current' => true],
    ]),
    'cfg' => [
        'mode' => YandexMapsConfig::mode(),
        'storefront_url' => YandexMapsConfig::storefrontUrl(),
        'feed_token' => YandexMapsConfig::feedToken(),
        'currency' => YandexMapsConfig::currency(),
        'api_base_url' => YandexMapsConfig::apiBaseUrl(),
        'oauth_token_set' => YandexMapsConfig::oauthToken() !== '',
        'webhook_secret_set' => YandexMapsConfig::webhookSecret() !== '',
        'horizon_days' => YandexMapsConfig::horizonDays(),
        'cron_enabled' => YandexMapsConfig::cronEnabled(),
    ],
], 'layout', 'yandex_maps');
