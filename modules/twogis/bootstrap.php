<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/TwogisConfig.php';
require_once __DIR__ . '/lib/TwogisRepository.php';
require_once __DIR__ . '/lib/TwogisYmlExporter.php';
require_once __DIR__ . '/lib/TwogisPartnerClient.php';
require_once __DIR__ . '/lib/TwogisScheduleExporter.php';
require_once __DIR__ . '/lib/TwogisBookingHandler.php';
require_once __DIR__ . '/lib/TwogisWidget.php';

ModuleManager::registerMenuGroup('twogis.menu.group', 1260, '/twogis');

ModuleManager::registerRoute('/twogis', [
    'module' => 'twogis',
    'methods' => ['GET', 'POST'],
    'permission' => 'twogis.view',
    'handler' => static function (): void {
        require base_path('modules/twogis/pages/status.php');
    },
]);

ModuleManager::registerRoute('/twogis/settings', [
    'module' => 'twogis',
    'methods' => ['GET', 'POST'],
    'permission' => 'twogis.edit',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/twogis/pages/settings.php');
    },
]);

ModuleManager::registerRoute('/twogis/feed.xml', [
    'module' => 'twogis',
    'methods' => ['GET'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/twogis/pages/feed.php');
    },
]);

ModuleManager::registerRoute('/twogis/export.csv', [
    'module' => 'twogis',
    'methods' => ['GET'],
    'permission' => 'twogis.view',
    'handler' => static function (): void {
        require base_path('modules/twogis/pages/export_csv.php');
    },
]);

ModuleManager::registerRoute('/twogis/webhook', [
    'module' => 'twogis',
    'methods' => ['POST'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/twogis/pages/webhook.php');
    },
]);

Cron::register('twogis.push_schedule', [
    'module' => 'twogis',
    'label' => 'twogis.cron.push_schedule',
    'every' => 15,
    'handler' => static function (): array {
        if (!TwogisConfig::cronEnabled()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'cron disabled'];
        }
        return TwogisScheduleExporter::pushSchedule();
    },
]);
