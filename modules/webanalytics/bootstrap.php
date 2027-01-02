<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/WebAnalyticsConfig.php';
require_once __DIR__ . '/lib/WebAnalyticsHll.php';
require_once __DIR__ . '/lib/WebAnalyticsUa.php';
require_once __DIR__ . '/lib/WebAnalyticsThrottle.php';
require_once __DIR__ . '/lib/WebAnalyticsMmdb.php';
require_once __DIR__ . '/lib/WebAnalyticsGeoip.php';
require_once __DIR__ . '/lib/WebAnalyticsRepository.php';
require_once __DIR__ . '/lib/WebAnalyticsCollect.php';
require_once __DIR__ . '/lib/WebAnalyticsHostHooks.php';
require_once __DIR__ . '/lib/WebAnalyticsAdvisor.php';
require_once __DIR__ . '/lib/WebAnalyticsBiContrib.php';

if (class_exists('DemoMode', false)) {
    DemoMode::allowMutation('/webanalytics/collect');
}

ModuleManager::registerRoute('/webanalytics', [
    'module' => 'webanalytics',
    'methods' => ['GET'],
    'permission' => 'webanalytics.view',
    'handler' => static function (): void {
        require base_path('modules/webanalytics/pages/index.php');
    },
]);
ModuleManager::registerRoute('/webanalytics/goals', [
    'module' => 'webanalytics',
    'methods' => ['GET', 'POST'],
    'permission' => 'webanalytics.view',
    'handler' => static function (): void {
        require base_path('modules/webanalytics/pages/goals.php');
    },
]);
ModuleManager::registerRoute('/webanalytics/settings', [
    'module' => 'webanalytics',
    'methods' => ['GET', 'POST'],
    'permission' => 'webanalytics.admin',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/webanalytics/pages/settings.php');
    },
]);
ModuleManager::registerRoute('/webanalytics/collect', [
    'module' => 'webanalytics',
    'methods' => ['POST', 'OPTIONS'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/webanalytics/pages/collect.php');
    },
]);
ModuleManager::registerRoute('/webanalytics/t.js', [
    'module' => 'webanalytics',
    'methods' => ['GET'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/webanalytics/pages/tracker.php');
    },
]);

EventBus::on('sites.host_edit.sections', [WebAnalyticsHostHooks::class, 'onSections']);
EventBus::on('sites.host_edit.save', [WebAnalyticsHostHooks::class, 'onSave']);
EventBus::on('sites.page.inject', [WebAnalyticsHostHooks::class, 'onPageInject']);
EventBus::on('advisor.collect', [WebAnalyticsAdvisor::class, 'collect']);
EventBus::on('bi.datasets', [WebAnalyticsBiContrib::class, 'onDatasets']);
EventBus::on('bi.recipes', [WebAnalyticsBiContrib::class, 'onRecipes']);
EventBus::on('bi.filter_options', [WebAnalyticsBiContrib::class, 'onFilterOptions']);

Cron::register('webanalytics.purge', [
    'module' => 'webanalytics',
    'label' => 'webanalytics.cron.purge',
    'daily_at' => '03:20',
    'handler' => static function (): array {
        if (!WebAnalyticsRepository::ready()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'schema missing'];
        }
        $n = WebAnalyticsRepository::purgeOlderThan(WebAnalyticsConfig::retentionDays());
        return ['ok' => true, 'processed' => $n];
    },
]);

Health::register('webanalytics.collect', 'webanalytics', static function (): array {
    if (!WebAnalyticsRepository::ready()) {
        return [
            'status' => 'fail',
            'message' => 'analytics tables missing',
            'meta' => ['tracked' => 0, 'geoip' => false],
        ];
    }
    $geo = WebAnalyticsGeoip::available();
    $n = WebAnalyticsRepository::trackingEnabledCount();
    $msg = $n . ' tracked host(s); geoip ' . ($geo ? 'present' : 'missing');
    return [
        'status' => $geo ? 'ok' : 'degraded',
        'message' => $msg,
        'meta' => ['tracked' => $n, 'geoip' => $geo],
    ];
});
