<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/YandexDirectConfig.php';
require_once __DIR__ . '/lib/YandexDirectRepository.php';
require_once __DIR__ . '/lib/YandexDirectClient.php';
require_once __DIR__ . '/lib/YandexDirectSync.php';

// Shared rail section for advertising integrations (same key in google_ads → merged).
ModuleManager::registerMenuGroup('ads.menu.group', 430, '/yandex-direct', '📢');

ModuleManager::registerRoute('/yandex-direct', [
    'module' => 'yandex_direct',
    'methods' => ['GET', 'POST'],
    'permission' => 'yandex_direct.view',
    'handler' => static function (): void {
        require base_path('modules/yandex_direct/pages/index.php');
    },
]);

Cron::register('yandex_direct.sync', [
    'module' => 'yandex_direct',
    'label' => 'yandex_direct.cron.sync',
    'daily_at' => '04:30',
    'handler' => static function (): array {
        if (!YandexDirectConfig::cronEnabled()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'cron disabled'];
        }
        if (!YandexDirectRepository::ready()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'schema missing'];
        }
        $r = YandexDirectSync::syncAll();
        if ($r['synced'] === 0 && $r['failed'] === 0) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'no accounts with token'];
        }
        return ['ok' => $r['ok'], 'message' => $r['message']];
    },
]);
