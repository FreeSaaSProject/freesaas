<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/NapopravkuConfig.php';
require_once __DIR__ . '/lib/NapopravkuRepository.php';
require_once __DIR__ . '/lib/NapopravkuRtaClient.php';
require_once __DIR__ . '/lib/NapopravkuExporter.php';
require_once __DIR__ . '/lib/NapopravkuAppointmentPoller.php';

ModuleManager::registerMenuGroup('napopravku.menu.group', 1255, '/napopravku');

ModuleManager::registerRoute('/napopravku', [
    'module' => 'napopravku',
    'methods' => ['GET', 'POST'],
    'permission' => 'napopravku.view',
    'handler' => static function (): void {
        require base_path('modules/napopravku/pages/status.php');
    },
]);

ModuleManager::registerRoute('/napopravku/settings', [
    'module' => 'napopravku',
    'methods' => ['GET', 'POST'],
    'permission' => 'napopravku.edit',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/napopravku/pages/settings.php');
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
    $napopravkuDoc = NapopravkuRepository::getDoctorByUserId($userId) ?? [];
    $napopravkuProducts = Database::tableExists('base_goods')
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
    if ($userId > 0 && array_key_exists('napopravku_present', $post)) {
        NapopravkuRepository::upsertDoctor($userId, [
            'EXTERNAL_ID' => (string)($post['napopravku_external_id'] ?? ''),
            'PROFILE_URL' => (string)($post['napopravku_profile_url'] ?? ''),
            'BOOKING_ENABLED' => !empty($post['napopravku_booking_enabled']) ? 1 : 0,
            'SPECIALTY' => (string)($post['napopravku_specialty'] ?? ''),
            'PRIMARY_PRODUCT_ID' => (int)($post['napopravku_primary_product_id'] ?? 0),
        ]);
    }
    return $payload;
});

Cron::register('napopravku.poll_appointments', [
    'module' => 'napopravku',
    'label' => 'napopravku.cron.poll_appointments',
    'every' => 5,
    'handler' => static function (): array {
        if (!NapopravkuConfig::cronEnabled()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'cron disabled'];
        }
        return NapopravkuAppointmentPoller::poll();
    },
]);

Cron::register('napopravku.push_schedule', [
    'module' => 'napopravku',
    'label' => 'napopravku.cron.push_schedule',
    'every' => 10,
    'handler' => static function (): array {
        if (!NapopravkuConfig::cronEnabled()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'cron disabled'];
        }
        return NapopravkuExporter::pushSchedule();
    },
]);

Cron::register('napopravku.push_catalog', [
    'module' => 'napopravku',
    'label' => 'napopravku.cron.push_catalog',
    'daily_at' => '04:00',
    'handler' => static function (): array {
        if (!NapopravkuConfig::cronEnabled()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'cron disabled'];
        }
        return NapopravkuExporter::pushCatalog();
    },
]);
