<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/YandexMapsConfig.php';
require_once __DIR__ . '/lib/YandexMapsRepository.php';
require_once __DIR__ . '/lib/YandexYmlExporter.php';
require_once __DIR__ . '/lib/YandexPartnerClient.php';
require_once __DIR__ . '/lib/YandexScheduleExporter.php';
require_once __DIR__ . '/lib/YandexBookingHandler.php';
require_once __DIR__ . '/lib/YandexMapsWidget.php';

ModuleManager::registerMenuGroup('yandex_maps.menu.group', 1260, '/yandex-maps');

ModuleManager::registerRoute('/yandex-maps', [
    'module' => 'yandex_maps',
    'methods' => ['GET', 'POST'],
    'permission' => 'yandex_maps.view',
    'handler' => static function (): void {
        require base_path('modules/yandex_maps/pages/status.php');
    },
]);

ModuleManager::registerRoute('/yandex-maps/settings', [
    'module' => 'yandex_maps',
    'methods' => ['GET', 'POST'],
    'permission' => 'yandex_maps.edit',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/yandex_maps/pages/settings.php');
    },
]);

ModuleManager::registerRoute('/yandex-maps/feed.xml', [
    'module' => 'yandex_maps',
    'methods' => ['GET'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/yandex_maps/pages/feed.php');
    },
]);

ModuleManager::registerRoute('/yandex-maps/export.csv', [
    'module' => 'yandex_maps',
    'methods' => ['GET'],
    'permission' => 'yandex_maps.view',
    'handler' => static function (): void {
        require base_path('modules/yandex_maps/pages/export_csv.php');
    },
]);

ModuleManager::registerRoute('/yandex-maps/webhook', [
    'module' => 'yandex_maps',
    'methods' => ['POST'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/yandex_maps/pages/webhook.php');
    },
]);

Cron::register('yandex_maps.push_schedule', [
    'module' => 'yandex_maps',
    'label' => 'yandex_maps.cron.push_schedule',
    'every' => 15,
    'handler' => static function (): array {
        if (!YandexMapsConfig::cronEnabled()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'cron disabled'];
        }
        return YandexScheduleExporter::pushSchedule();
    },
]);
