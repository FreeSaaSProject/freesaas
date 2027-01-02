<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ProdoctorovConfig.php';
require_once __DIR__ . '/lib/ProdoctorovRepository.php';
require_once __DIR__ . '/lib/MedflexClient.php';
require_once __DIR__ . '/lib/ProdoctorovScheduleExporter.php';
require_once __DIR__ . '/lib/ProdoctorovBookingHandler.php';
require_once __DIR__ . '/lib/ProdoctorovWidget.php';

ModuleManager::registerMenuGroup('prodoctorov.menu.group', 1250, '/prodoctorov');

ModuleManager::registerRoute('/prodoctorov', [
    'module' => 'prodoctorov',
    'methods' => ['GET', 'POST'],
    'permission' => 'prodoctorov.view',
    'handler' => static function (): void {
        require base_path('modules/prodoctorov/pages/status.php');
    },
]);

ModuleManager::registerRoute('/prodoctorov/settings', [
    'module' => 'prodoctorov',
    'methods' => ['GET', 'POST'],
    'permission' => 'prodoctorov.edit',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/prodoctorov/pages/settings.php');
    },
]);

ModuleManager::registerRoute('/prodoctorov/webhook', [
    'module' => 'prodoctorov',
    'methods' => ['POST'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/prodoctorov/pages/webhook.php');
    },
]);

EventBus::on('core.user_edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $user = $payload['user'] ?? null;
    if (!is_array($user) || empty($user['ID'])) {
        return $payload;
    }
    $userId = (int)$user['ID'];
    $prodoctorovDoc = ProdoctorovRepository::getDoctorByUserId($userId) ?? [];
    $prodoctorovProducts = Database::tableExists('base_goods')
        ? Database::fetchAll('SELECT ID, NAME FROM base_goods WHERE ENABLED = 1 ORDER BY NAME ASC LIMIT 500')
        : [];
    ob_start();
    require __DIR__ . '/views/_user_edit_section.php';
    $payload['html_extra'] = ($payload['html_extra'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('core.user_edit.save', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $userId = (int)($payload['user_id'] ?? ($payload['user']['ID'] ?? 0));
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    if ($userId > 0 && array_key_exists('prodoctorov_present', $post)) {
        ProdoctorovRepository::upsertDoctor($userId, [
            'EXTERNAL_ID' => (string)($post['prodoctorov_external_id'] ?? ''),
            'PROFILE_URL' => (string)($post['prodoctorov_profile_url'] ?? ''),
            'BOOKING_ENABLED' => !empty($post['prodoctorov_booking_enabled']) ? 1 : 0,
            'SPECIALTY' => (string)($post['prodoctorov_specialty'] ?? ''),
            'PRIMARY_PRODUCT_ID' => (int)($post['prodoctorov_primary_product_id'] ?? 0),
            'AGE_MIN' => (int)($post['prodoctorov_age_min'] ?? 0),
            'AGE_MAX' => (int)($post['prodoctorov_age_max'] ?? 99),
        ]);
    }
    return $payload;
});

Cron::register('prodoctorov.push_schedule', [
    'module' => 'prodoctorov',
    'label' => 'prodoctorov.cron.push_schedule',
    'every' => 15,
    'handler' => static function (): array {
        if (!ProdoctorovConfig::cronEnabled()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'cron disabled'];
        }
        return ProdoctorovScheduleExporter::pushSchedule();
    },
]);

Cron::register('prodoctorov.sync_meta', [
    'module' => 'prodoctorov',
    'label' => 'prodoctorov.cron.sync_meta',
    'daily_at' => '04:30',
    'handler' => static function (): array {
        if (!ProdoctorovConfig::cronEnabled() || ProdoctorovConfig::clinicToken() === '') {
            return ['ok' => true, 'skipped' => 1, 'message' => 'cron or clinic_token disabled'];
        }
        return ProdoctorovScheduleExporter::syncDoctorMeta();
    },
]);
