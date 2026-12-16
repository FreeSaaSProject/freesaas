<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/GoogleAdsConfig.php';
require_once __DIR__ . '/lib/GoogleAdsRepository.php';

// Shared rail section for advertising integrations (same key in yandex_direct → merged).
ModuleManager::registerMenuGroup('ads.menu.group', 430, '/google-ads', '📢');

ModuleManager::registerRoute('/google-ads', [
    'module' => 'google_ads',
    'methods' => ['GET', 'POST'],
    'permission' => 'google_ads.view',
    'handler' => static function (): void {
        require base_path('modules/google_ads/pages/index.php');
    },
]);

ModuleManager::registerRoute('/google-ads/settings', [
    'module' => 'google_ads',
    'methods' => ['GET', 'POST'],
    'permission' => 'google_ads.admin',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/google_ads/pages/settings.php');
    },
]);

// Machine endpoint for the Google Ads Script push: own auth (shared secret or agent token), no session CSRF.
ModuleManager::registerRoute('/google-ads/ingest', [
    'module' => 'google_ads',
    'methods' => ['POST'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/google_ads/pages/ingest.php');
    },
]);
