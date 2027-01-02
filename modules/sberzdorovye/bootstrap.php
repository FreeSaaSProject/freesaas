<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/SberzdorovyeConfig.php';
require_once __DIR__ . '/lib/SberzdorovyeRepository.php';
require_once __DIR__ . '/lib/SberzdorovyeApiHandler.php';

ModuleManager::registerMenuGroup('sberzdorovye.menu.group', 1260, '/sberzdorovye');

ModuleManager::registerRoute('/sberzdorovye', [
    'module' => 'sberzdorovye',
    'methods' => ['GET', 'POST'],
    'permission' => 'sberzdorovye.view',
    'handler' => static function (): void {
        require base_path('modules/sberzdorovye/pages/status.php');
    },
]);

ModuleManager::registerRoute('/sberzdorovye/settings', [
    'module' => 'sberzdorovye',
    'methods' => ['GET', 'POST'],
    'permission' => 'sberzdorovye.edit',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/sberzdorovye/pages/settings.php');
    },
]);

ModuleManager::registerRoute('/sberzdorovye/api/{action}', [
    'module' => 'sberzdorovye',
    'methods' => ['GET', 'POST'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/sberzdorovye/pages/api.php');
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
    $sberzdorovyeDoc = SberzdorovyeRepository::getDoctorByUserId($userId) ?? [];
    $sberzdorovyeProducts = Database::tableExists('base_goods')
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
    if ($userId > 0 && array_key_exists('sberzdorovye_present', $post)) {
        SberzdorovyeRepository::upsertDoctor($userId, [
            'EXTERNAL_ID' => (string)($post['sberzdorovye_external_id'] ?? ''),
            'PROFILE_URL' => (string)($post['sberzdorovye_profile_url'] ?? ''),
            'BOOKING_ENABLED' => !empty($post['sberzdorovye_booking_enabled']) ? 1 : 0,
            'SPECIALTY' => (string)($post['sberzdorovye_specialty'] ?? ''),
            'PRIMARY_PRODUCT_ID' => (int)($post['sberzdorovye_primary_product_id'] ?? 0),
        ]);
    }
    return $payload;
});
