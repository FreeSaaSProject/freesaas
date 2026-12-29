<?php
declare(strict_types=1);

/**
 * GET|POST /configurator/d/{token} — personal link a manager sends from the deal card.
 * The client sees the configuration of that deal and may correct it; the token is signed,
 * nothing about the deal except the picks is exposed.
 */
$token = (string)(Router::param('token') ?? '');
$dealId = ConfiguratorLink::dealId($token);
$wantsJson = AgentHttp::wantsJson();
header('X-Robots-Tag: noindex, nofollow');

if ($dealId < 1) {
    if ($wantsJson) {
        AgentHttp::error(t('configurator.link.dead'), 404);

        return;
    }
    http_response_code(404);
    View::render('public', [
        'title' => t('configurator.link.dead_title'),
        'mode' => 'not_found',
    ], 'layout_auth', 'configurator');

    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!ConfiguratorThrottle::allow(Auth::requestIp())) {
        AgentHttp::error(t('configurator.err.too_many'), 429);

        return;
    }
    $in = ConfiguratorApi::input();
    try {
        $res = ConfiguratorStore::save($dealId, $in, ConfiguratorStore::ORIGIN_CLIENT);
        ConfiguratorHooks::note($dealId, t('configurator.note.client'), $res['changes'], 0);
    } catch (Throwable $e) {
        AgentHttp::error(t('configurator.widget.err_send'), 500);

        return;
    }
    AgentHttp::emit(['ok' => true]);

    return;
}

if ($wantsJson) {
    $state = ConfiguratorStore::get($dealId) ?? ConfiguratorStore::normalize(['origin' => ConfiguratorStore::ORIGIN_MANAGER]);
    AgentHttp::emit(ConfiguratorApi::widget('client', $state));

    return;
}

$state = ConfiguratorStore::get($dealId);
$lede = ($state === null || $state['items'] === [])
    ? t('configurator.link.lede_empty')
    : t('configurator.link.lede');
$attrs = ConfiguratorWidget::clientAttrs($token);
if (ConfiguratorHosts::currentEnabled() && class_exists('SitesFront', false)) {
    ConfiguratorWidget::request($attrs);
    SitesFront::renderPage([
        'id' => 0,
        'name' => t('configurator.link.title'),
        'content' => ConfiguratorWidget::pageBody($lede),
        'link' => '/configurator/d/' . $token,
        'link_rw' => '/configurator/d/' . $token,
        'parent_to' => 0,
        'enabled' => 1,
        'site_host_id' => SitesHostContext::id(),
        'bg_url' => '',
        'num' => 0,
        'datas' => '',
        'meta_title' => t('configurator.link.title'),
        'meta_descr' => '',
    ]);

    return;
}

View::render('public', [
    'title' => t('configurator.link.title'),
    'mode' => 'widget',
    'lede' => $lede,
    'slot' => ConfiguratorWidget::slot($attrs),
], 'layout_auth', 'configurator');
