<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = AgentHttp::wantsJson() ? AgentHttp::jsonBody() : $_POST;
    TwogisConfig::save($in);
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit(['ok' => true, 'config' => TwogisConfig::maskedSummary()]);
    }
    flash_set('ok', t('twogis.settings.saved'));
    redirect('/twogis/settings');
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'config' => TwogisConfig::maskedSummary()]);
}

View::render('settings', [
    'title' => t('twogis.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('twogis.menu.status'), 'href' => '/twogis'],
        ['label' => t('twogis.menu.settings'), 'current' => true],
    ]),
    'cfg' => [
        'mode' => TwogisConfig::mode(),
        'storefront_url' => TwogisConfig::storefrontUrl(),
        'feed_token' => TwogisConfig::feedToken(),
        'currency' => TwogisConfig::currency(),
        'api_base_url' => TwogisConfig::apiBaseUrl(),
        'api_key_set' => TwogisConfig::apiKey() !== '',
        'webhook_secret_set' => TwogisConfig::webhookSecret() !== '',
        'horizon_days' => TwogisConfig::horizonDays(),
        'cron_enabled' => TwogisConfig::cronEnabled(),
    ],
], 'layout', 'twogis');
