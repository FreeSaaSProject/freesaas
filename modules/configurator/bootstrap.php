<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ConfiguratorManifest.php';
require_once __DIR__ . '/lib/ConfiguratorSchema.php';
require_once __DIR__ . '/lib/ConfiguratorIndustries.php';
require_once __DIR__ . '/lib/ConfiguratorIcons.php';
require_once __DIR__ . '/lib/ConfiguratorCatalog.php';
require_once __DIR__ . '/lib/ConfiguratorEngine.php';
require_once __DIR__ . '/lib/ConfiguratorPlan.php';
require_once __DIR__ . '/lib/ConfiguratorStore.php';
require_once __DIR__ . '/lib/ConfiguratorScope.php';
require_once __DIR__ . '/lib/ConfiguratorHosts.php';
require_once __DIR__ . '/lib/ConfiguratorLink.php';
require_once __DIR__ . '/lib/ConfiguratorShare.php';
require_once __DIR__ . '/lib/ConfiguratorThrottle.php';
require_once __DIR__ . '/lib/ConfiguratorWidget.php';
require_once __DIR__ . '/lib/ConfiguratorApi.php';
require_once __DIR__ . '/lib/ConfiguratorHooks.php';

Assets::register('configurator', [
    'css' => ['configurator.css'],
    'js' => ['configurator.js'],
]);
// Same title as the `sites` section: the rail merges both into «Site» (the lower weight of
// `sites` keeps its key), so the screen is one more tab of the site settings.
ModuleManager::registerMenuGroup('configurator.menu.group', 1451, '/configurator/settings', '🌐');

EventBus::on('intake.request.accepted', [ConfiguratorHooks::class, 'onIntakeAccepted']);
EventBus::on('sites.page.render', [ConfiguratorWidget::class, 'onPageRender']);
EventBus::on('sites.page.inject', [ConfiguratorWidget::class, 'onPageInject']);

// Public: the widget on a site and the personal link of a deal.
ModuleManager::registerRoute('/configurator', [
    'module' => 'configurator',
    'methods' => ['GET'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/configurator/pages/page.php');
    },
]);

ModuleManager::registerRoute('/configurator/catalog.json', [
    'module' => 'configurator',
    'methods' => ['GET'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/configurator/pages/catalog.php');
    },
]);

ModuleManager::registerRoute('/configurator/icon/{id}/{file}', [
    'module' => 'configurator',
    'methods' => ['GET'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/configurator/pages/icon.php');
    },
]);

Cron::register('configurator.icons', [
    'module' => 'configurator',
    'label' => 'configurator.cron.icons',
    'every' => 30,
    'handler' => static function (): array {
        return ConfiguratorIcons::warm(30);
    },
]);

ModuleManager::registerRoute('/configurator/request', [
    'module' => 'configurator',
    'methods' => ['POST'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/configurator/pages/request.php');
    },
]);

ModuleManager::registerRoute('/configurator/d/{token}', [
    'module' => 'configurator',
    'methods' => ['GET', 'POST'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/configurator/pages/client.php');
    },
]);

if (class_exists('AppRuntime', false) && AppRuntime::isStorefront()) {
    return;
}

EventBus::on('core.module.validate', [ConfiguratorHooks::class, 'onModuleValidate']);
EventBus::on('crm.deal.sections', [ConfiguratorHooks::class, 'onDealSections']);
EventBus::on('sites.host_edit.sections', [ConfiguratorHooks::class, 'onHostEditSections']);
EventBus::on('sites.host_edit.save', [ConfiguratorHooks::class, 'onHostEditSave']);

ModuleManager::registerRoute('/configurator/deals/{id}', [
    'module' => 'configurator',
    'methods' => ['GET', 'POST'],
    'permission' => 'configurator.view',
    'handler' => static function (): void {
        require base_path('modules/configurator/pages/deal.php');
    },
]);

ModuleManager::registerRoute('/configurator/settings', [
    'module' => 'configurator',
    'methods' => ['GET', 'POST'],
    'permission' => 'configurator.view',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/configurator/pages/settings.php');
    },
]);
