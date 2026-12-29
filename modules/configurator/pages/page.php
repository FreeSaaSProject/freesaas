<?php
declare(strict_types=1);

/**
 * GET /configurator — ready-made page with the widget on a storefront host that has the
 * switch on. Staff open the same address on the admin host as a preview.
 */
$storefront = ConfiguratorHosts::currentEnabled() && class_exists('SitesFront', false);
if (!$storefront && !Auth::can('configurator.view')) {
    // Switch is off: the address does not exist, same answer as any unknown page.
    if (class_exists('AppRuntime', false) && AppRuntime::isStorefront() && class_exists('SitesFront', false)) {
        SitesFront::renderNotFound('/configurator');

        return;
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('core.router.err.not_found_public'),
    ], 'layout_auth');

    return;
}

if ($storefront) {
    ConfiguratorWidget::request(ConfiguratorWidget::siteAttrs());
    SitesFront::renderPage([
        'id' => 0,
        'name' => t('configurator.page.title'),
        'content' => ConfiguratorWidget::pageBody(t('configurator.page.lede')),
        'link' => '/configurator',
        'link_rw' => '/configurator',
        'parent_to' => 0,
        'enabled' => 1,
        'site_host_id' => SitesHostContext::id(),
        'bg_url' => '',
        'num' => 0,
        'datas' => '',
        'meta_title' => t('configurator.page.title'),
        'meta_descr' => t('configurator.page.lede'),
    ]);

    return;
}

View::render('preview', [
    'title' => t('configurator.page.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('configurator.menu.preview'), 'current' => true],
    ]),
    'slot' => ConfiguratorWidget::slot(ConfiguratorWidget::siteAttrs()),
], 'layout', 'configurator');
