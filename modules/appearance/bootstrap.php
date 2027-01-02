<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/AppearanceConfig.php';
require_once __DIR__ . '/lib/AppearancePacks.php';

Assets::register('appearance', [
    'css' => ['appearance.css'],
    'js' => ['appearance.js'],
]);

if (class_exists('DemoMode', false)) {
    DemoMode::allowMutation('/appearance/preview');
}

ModuleManager::registerRoute('/appearance', [
    'module' => 'appearance',
    'methods' => ['GET', 'POST'],
    'permission' => 'appearance.view',
    'handler' => static function (): void {
        require base_path('modules/appearance/pages/settings.php');
    },
]);

// Auth-only: chrome picker is shown to every staff user; pack is a personal UserPref.
ModuleManager::registerRoute('/appearance/preview', [
    'module' => 'appearance',
    'methods' => ['POST'],
    'handler' => static function (): void {
        require base_path('modules/appearance/pages/preview.php');
    },
]);

// Auth-only (no permission): pack CSS must load for every staff user.
ModuleManager::registerRoute('/appearance/pack-asset/{id}/{file}', [
    'module' => 'appearance',
    'methods' => ['GET'],
    'handler' => static function (): void {
        require base_path('modules/appearance/pages/pack_asset.php');
    },
]);

ModuleManager::registerRoute('/appearance/export/{id}', [
    'module' => 'appearance',
    'methods' => ['GET'],
    'permission' => 'appearance.manage',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/appearance/pages/export.php');
    },
]);

EventBus::on('core.layout.gate', static function ($payload) {
    if (!is_array($payload) || !Auth::check()) {
        return $payload;
    }
    Assets::need('appearance');
    $resolved = AppearancePacks::resolve();
    $payload['appearance_pack'] = $resolved['pack'];
    $payload['appearance_ny'] = '';
    $payload['js_i18n'] = is_array($payload['js_i18n'] ?? null) ? $payload['js_i18n'] : [];
    $payload['js_i18n']['appearance.picker_aria'] = t('appearance.picker_aria');
    $payload['js_i18n']['appearance.pack.stock'] = t('appearance.pack.stock');
    $payload['js_i18n']['appearance.theme_light'] = t('appearance.theme_light');
    $payload['js_i18n']['appearance.theme_dark'] = t('appearance.theme_dark');
    $payload['js_i18n']['appearance.theme_system'] = t('appearance.theme_system');
    $payload['js_i18n']['appearance.link_dashboard'] = t('appearance.link_dashboard');

    $catalog = AppearancePacks::pickerCatalog();
    $payload['page_context_json'] = (string)($payload['page_context_json'] ?? '');
    // Inject picker config for appearance.js (alongside any other page_context).
    $cfg = [
        'pack' => $resolved['pack'],
        'packs' => $catalog,
        'dashboard' => '/dashboard',
        'setPackUrl' => '/appearance/preview',
    ];
    $payload['floating'] = (string)($payload['floating'] ?? '')
        . '<script>window.FREESAAS_APPEARANCE=' . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) . ';</script>';

    return $payload;
});

EventBus::on('core.layout.theme.resolve', static function ($payload) {
    if (!is_array($payload)) {
        $payload = [];
    }
    $resolved = AppearancePacks::resolve();
    $payload['pack'] = $resolved['pack'];
    $payload['ny'] = '';
    return $payload;
});

EventBus::on('core.dashboard.rail_options', static function ($payload) {
    if (!is_array($payload) || !Auth::can('appearance.view')) {
        return $payload;
    }
    $uid = Auth::userId();
    $userPack = class_exists('UserPrefsRepository', false)
        ? (string)(UserPrefsRepository::get($uid, AppearancePacks::PREF_PACK) ?? '')
        : '';
    $active = AppearancePacks::resolvePackId($uid);
    $packs = AppearancePacks::listAll();
    $html = '<fieldset class="appearance-rail-opts"><legend>' . te('appearance.menu.settings') . '</legend>';
    $html .= '<label>' . te('appearance.field.my_pack')
        . '<select name="appearance_pack">'
        . '<option value="stock"' . ($active === '' ? ' selected' : '') . '>'
        . e(t('appearance.pack.stock')) . '</option>';
    foreach ($packs as $p) {
        $sel = $active === $p['id'] ? ' selected' : '';
        $html .= '<option value="' . e($p['id']) . '"' . $sel . '>'
            . e(t($p['name'])) . '</option>';
    }
    $html .= '</select></label>';
    $html .= '<p class="muted"><a href="/appearance">' . te('appearance.menu.settings') . '</a></p>';
    $html .= '</fieldset>';
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('core.dashboard.rail_options_save', static function ($payload) {
    if (!is_array($payload) || !Auth::can('appearance.view')) {
        return $payload;
    }
    $uid = (int)($payload['user_id'] ?? Auth::userId());
    if ($uid < 1 || !class_exists('UserPrefsRepository', false)) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : $_POST;
    if (!array_key_exists('appearance_pack', $post)) {
        return $payload;
    }
    $raw = trim((string)$post['appearance_pack']);
    if ($raw === '' || $raw === 'stock' || $raw === 'none') {
        UserPrefsRepository::set($uid, AppearancePacks::PREF_PACK, 'stock');
        return $payload;
    }
    $pack = AppearanceConfig::safeId($raw);
    if ($pack !== '' && AppearancePacks::get($pack) !== null) {
        UserPrefsRepository::set($uid, AppearancePacks::PREF_PACK, $pack);
    }
    return $payload;
});

EventBus::on('update.local.detect', static function ($payload) {
    if (!is_array($payload) || is_array($payload['detected'] ?? null)) {
        return $payload;
    }
    $root = (string)($payload['root'] ?? '');
    if ($root === '' || !is_file($root . '/pack.json')) {
        return $payload;
    }
    $raw = json_decode((string)@file_get_contents($root . '/pack.json'), true);
    if (!is_array($raw)) {
        return $payload;
    }
    $id = AppearanceConfig::safeId((string)($raw['id'] ?? ''));
    if ($id === '') {
        return $payload;
    }
    $payload['detected'] = [
        'kind' => 'appearance_pack',
        'id' => $id,
        'version' => (string)($raw['version'] ?? '0.0.0'),
        'root' => $root,
    ];
    return $payload;
});

EventBus::on('update.local.import', static function ($payload) {
    if (!is_array($payload) || is_array($payload['result'] ?? null)) {
        return $payload;
    }
    $detected = is_array($payload['detected'] ?? null) ? $payload['detected'] : [];
    if (($detected['kind'] ?? '') !== 'appearance_pack') {
        return $payload;
    }
    $r = AppearancePacks::installFromDir((string)($detected['root'] ?? ''));
    if (empty($r['ok'])) {
        $payload['result'] = [
            'ok' => false,
            'error' => (string)($r['error'] ?? 'Pack install failed'),
            'http' => 400,
        ];
        return $payload;
    }
    $payload['result'] = [
        'ok' => true,
        'kind' => 'appearance_pack',
        'id' => (string)$r['id'],
        'version' => (string)($r['version'] ?? ($detected['version'] ?? '0.0.0')),
        'files_copied' => 0,
        'http' => 200,
    ];
    return $payload;
});

EventBus::on('update.local.export', static function ($payload) {
    if (!is_array($payload) || !empty($payload['src'])) {
        return $payload;
    }
    if (($payload['kind'] ?? '') !== 'appearance_pack') {
        return $payload;
    }
    $id = AppearanceConfig::safeId((string)($payload['id'] ?? ''));
    $src = $id !== '' ? AppearancePacks::packDirForExport($id) : null;
    if ($src === null || !is_dir($src)) {
        $payload['error'] = 'Pack not found';
        $payload['http'] = 404;
        return $payload;
    }
    $ver = '0.0.0';
    if (is_file($src . '/pack.json')) {
        $meta = json_decode((string)@file_get_contents($src . '/pack.json'), true);
        if (is_array($meta)) {
            $ver = (string)($meta['version'] ?? '0.0.0');
        }
    }
    $payload['src'] = $src;
    $payload['filename'] = 'freesaas-appearance-pack-' . $id . '-' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $ver) . '.zip';
    return $payload;
});

EventBus::on('core.settings.sections', static function ($payload) {
    if (!is_array($payload) || !Auth::can('appearance.view')) {
        return $payload;
    }
    $payload['html'] = (string)($payload['html'] ?? '')
        . '<p class="muted">' . e(t('appearance.settings_summary', [
            'pack' => AppearanceConfig::defaultPack() ?: 'stock',
        ]))
        . ' <a href="/appearance">' . te('appearance.menu.settings') . '</a></p>';
    return $payload;
});
