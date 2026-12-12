<?php
declare(strict_types=1);

$message = '';
$error = '';
$canManage = Auth::can('appearance.manage') && Auth::capability('SUPERADMIN_ACCESS');
$uid = Auth::userId();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? 'save');
    try {
        if ($action === 'set_pack') {
            if (!class_exists('UserPrefsRepository', false)) {
                throw new RuntimeException(t('appearance.err.forbidden'));
            }
            $raw = trim((string)($_POST['pack_id'] ?? ''));
            if ($raw === '' || $raw === 'stock' || $raw === 'none') {
                UserPrefsRepository::set($uid, AppearancePacks::PREF_PACK, 'stock');
                $message = t('appearance.msg.pack_set', ['id' => t('appearance.pack.stock')]);
            } else {
                $pack = AppearanceConfig::safeId($raw);
                if ($pack === '' || AppearancePacks::get($pack) === null) {
                    throw new RuntimeException(t('appearance.err.unknown_pack'));
                }
                UserPrefsRepository::set($uid, AppearancePacks::PREF_PACK, $pack);
                $message = t('appearance.msg.pack_set', ['id' => $pack]);
            }
        } elseif (!$canManage) {
            throw new RuntimeException(t('appearance.err.forbidden'));
        } elseif ($action === 'upload_pack') {
            $file = $_FILES['pack_zip'] ?? null;
            if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new RuntimeException(t('appearance.err.no_file'));
            }
            if ((int)($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
                throw new RuntimeException(t('appearance.err.upload'));
            }
            $tmp = (string)($file['tmp_name'] ?? '');
            if ($tmp === '' || !is_uploaded_file($tmp)) {
                throw new RuntimeException(t('appearance.err.upload'));
            }
            if (!class_exists('UpdateLocalPackage', false)) {
                require_once base_path('app/Update/UpdateLocalPackage.php');
            }
            $report = UpdateLocalPackage::import($tmp, ['kinds' => ['appearance_pack']]);
            if (empty($report['ok'])) {
                throw new RuntimeException((string)($report['error'] ?? t('appearance.err.upload')));
            }
            $message = t('appearance.msg.uploaded', [
                'id' => (string)($report['id'] ?? ''),
                'version' => (string)($report['version'] ?? ''),
            ]);
        } elseif ($action === 'delete_pack') {
            $id = AppearanceConfig::safeId((string)($_POST['pack_id'] ?? ''));
            $r = AppearancePacks::deletePack($id);
            if (empty($r['ok'])) {
                throw new RuntimeException((string)($r['error'] ?? t('appearance.err.delete')));
            }
            $message = t('appearance.msg.deleted', ['id' => $id]);
        } else {
            AppearanceConfig::save([
                'default_pack' => (string)($_POST['default_pack'] ?? ''),
            ]);
            $message = t('appearance.msg.saved');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }

    if (class_exists('AgentHttp', false) && AgentHttp::wantsJson()) {
        if ($error !== '') {
            AgentHttp::error($error, 400);
        }
        AgentHttp::emit([
            'ok' => true,
            'message' => $message,
            'default_pack' => AppearanceConfig::defaultPack(),
            'resolve' => AppearancePacks::resolve(),
            'packs' => AppearancePacks::listAll(),
        ]);
    }
}

$packs = AppearancePacks::listAll();
$resolved = AppearancePacks::resolve();
$defaultPack = AppearanceConfig::defaultPack();

if (class_exists('AgentHttp', false) && AgentHttp::wantsJson() && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    AgentHttp::emit([
        'ok' => true,
        'default_pack' => $defaultPack,
        'resolve' => $resolved,
        'packs' => array_map(static function (array $p) use ($defaultPack): array {
            return [
                'id' => $p['id'],
                'name' => t($p['name']),
                'version' => $p['version'],
                'source' => $p['source'],
                'can_delete' => AppearancePacks::canDelete($p['id']),
                'is_default' => $p['id'] === $defaultPack,
            ];
        }, $packs),
    ]);
}

View::render('settings', [
    'title' => t('appearance.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('appearance.menu.settings'), 'current' => true],
    ]),
    'breadcrumbs_aria' => t('appearance.folder_aria'),
    'message' => $message,
    'error' => $error,
    'canManage' => $canManage,
    'defaultPack' => $defaultPack,
    'packs' => $packs,
    'resolved' => $resolved,
], 'layout', 'appearance');
