<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/SabyConfig.php';
require_once __DIR__ . '/lib/SabyClient.php';
require_once __DIR__ . '/lib/SabyItemsRepository.php';
require_once __DIR__ . '/lib/SabySyncService.php';

ModuleManager::registerRoute('/saby/settings', [
    'module' => 'saby',
    'methods' => ['GET', 'POST'],
    'permission' => 'saby.manage',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require __DIR__ . '/pages/settings.php';
    },
]);

ModuleManager::registerRoute('/saby/sync', [
    'module' => 'saby',
    'methods' => ['POST'],
    'permission' => 'saby.manage',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require __DIR__ . '/pages/sync.php';
    },
]);

if (class_exists('Cron')) {
    $pollMinutes = SabyConfig::pollMinutes();
    Cron::register('saby.poll', [
        'module' => 'saby',
        'every' => $pollMinutes * 60,
        'description' => 'saby.cron.poll_desc',
        'handler' => static function (): array {
            if (!SabyConfig::isConfigured()) {
                return ['ok' => true, 'skipped' => 'not_configured'];
            }
            return SabySyncService::poll();
        },
    ]);
}
