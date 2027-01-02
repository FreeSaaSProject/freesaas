<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/MediaOwners.php';
require_once __DIR__ . '/lib/MediaConfig.php';
require_once __DIR__ . '/lib/MediaImage.php';
require_once __DIR__ . '/lib/MediaStore.php';
require_once __DIR__ . '/lib/MediaPublic.php';
require_once __DIR__ . '/lib/MediaAttachmentsRepository.php';
require_once __DIR__ . '/lib/MediaRequirementsRepository.php';
require_once __DIR__ . '/lib/MediaAcl.php';
require_once __DIR__ . '/lib/MediaGate.php';
require_once __DIR__ . '/lib/MediaUpload.php';
require_once __DIR__ . '/lib/MediaUrlField.php';
require_once __DIR__ . '/lib/MediaAgentOps.php';

MediaOwners::register('base_procedures', [
    'kinds' => ['before', 'after', 'zone', 'other'],
    'visibility' => 'private',
    'allow_public' => false,
    'replace_kinds' => [],
    'upload_permission' => 'procedures.edit',
]);

// Articles (TYPE=1) as KB: images attached to news items (private, ACL = news view / edit).
MediaOwners::register('base_news', [
    'kinds' => ['image', 'other'],
    'visibility' => 'private',
    'allow_public' => false,
    'replace_kinds' => [],
    'upload_permission' => 'core.news',
]);

MediaOwners::register(MediaOwners::LIBRARY, [
    'kinds' => ['image', 'other'],
    'visibility' => 'public',
    'allow_public' => true,
    'replace_kinds' => [],
    'upload_permission' => 'media.upload',
    'library' => true,
]);

// Owner registry at boot must not touch MySQL (static CI / module-validate have no DB).
MediaOwners::register('base_users', [
    'kinds' => ['avatar', 'image'],
    'visibility' => 'public',
    'allow_public' => true,
    'replace_kinds' => ['avatar'],
    'upload_permission' => 'core.users',
]);

if (ModuleManager::isEnabled('catalog')) {
    MediaOwners::register('base_products', [
        'kinds' => ['cover', 'gallery', 'image'],
        'visibility' => 'public',
        'allow_public' => true,
        'replace_kinds' => ['cover'],
        'upload_permission' => 'catalog.edit',
    ]);
}

if (ModuleManager::isEnabled('sites')) {
    MediaOwners::register('base_page_categories', [
        'kinds' => ['bg', 'image'],
        'visibility' => 'public',
        'allow_public' => true,
        'replace_kinds' => ['bg'],
        'upload_permission' => 'sites.edit',
    ]);
    MediaOwners::register('base_promopages', [
        'kinds' => ['image'],
        'visibility' => 'public',
        'allow_public' => true,
        'replace_kinds' => [],
        'upload_permission' => 'sites.edit',
    ]);
}

Assets::register('media', [
    'css' => ['media.css'],
]);

MediaAgentOps::register();

// Public object URL — both admin and storefront runtimes.
ModuleManager::registerRoute('/media/o/{id}/{token}', [
    'module' => 'media',
    'methods' => ['GET'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/media/pages/public.php');
    },
]);

if (!AppRuntime::isAdmin()) {
    return;
}

BulkActions::register('media_attachments', 'delete', [
    'label' => 'media.bulk.delete',
    'permission' => 'media.manage',
    'capability' => 'SUPERADMIN_ACCESS',
    'confirm' => 'media.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        unset($params);
        return ['done' => MediaAttachmentsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

$super = [
    'module' => 'media',
    'permission' => 'media.manage',
    'capability' => 'SUPERADMIN_ACCESS',
];

ModuleManager::registerRoute('/media', array_merge($super, [
    'methods' => ['GET', 'POST'],
    'handler' => static function (): void {
        require base_path('modules/media/pages/list.php');
    },
]));

ModuleManager::registerRoute('/media/settings', array_merge($super, [
    'methods' => ['GET', 'POST'],
    'handler' => static function (): void {
        require base_path('modules/media/pages/settings.php');
    },
]));

ModuleManager::registerRoute('/media/requirements', [
    'module' => 'media',
    'methods' => ['GET', 'POST'],
    'handler' => static function (): void {
        require base_path('modules/media/pages/requirements.php');
    },
]);

ModuleManager::registerRoute('/media/upload', [
    'module' => 'media',
    'methods' => ['POST'],
    'handler' => static function (): void {
        require base_path('modules/media/pages/upload.php');
    },
]);

ModuleManager::registerRoute('/media/{id}/meta', [
    'module' => 'media',
    'methods' => ['POST'],
    'handler' => static function (): void {
        require base_path('modules/media/pages/meta.php');
    },
]);

ModuleManager::registerRoute('/media/owners', [
    'module' => 'media',
    'methods' => ['GET'],
    'handler' => static function (): void {
        require base_path('modules/media/pages/owners.php');
    },
]);

ModuleManager::registerRoute('/media/for-owner', [
    'module' => 'media',
    'methods' => ['GET'],
    'handler' => static function (): void {
        require base_path('modules/media/pages/for_owner.php');
    },
]);

ModuleManager::registerRoute('/media/file/{id}', [
    'module' => 'media',
    'methods' => ['GET'],
    'handler' => static function (): void {
        require base_path('modules/media/pages/file.php');
    },
]);

ModuleManager::registerRoute('/media/thumb/{id}', [
    'module' => 'media',
    'methods' => ['GET'],
    'handler' => static function (): void {
        require base_path('modules/media/pages/thumb.php');
    },
]);

EventBus::on('media.owner.acl', static function (array $payload): array {
    $table = (string)($payload['owner_table'] ?? '');
    $id = (int)($payload['owner_id'] ?? 0);
    if ($table === 'base_procedures' && $id > 0) {
        if (!class_exists('ProceduresRepository', false)
            && is_file(base_path('modules/procedures/lib/ProceduresRepository.php'))
        ) {
            require_once base_path('modules/procedures/lib/ProceduresRepository.php');
        }
        if (class_exists('ProceduresRepository', false)) {
            $row = ProceduresRepository::find($id);
            $payload['allowed'] = $row !== null && ProceduresRepository::canViewRow($row);
        }
        return $payload;
    }
    if ($table === 'base_news' && $id > 0) {
        if (!class_exists('NewsRepository', false)) {
            $payload['allowed'] = false;
            return $payload;
        }
        $row = NewsRepository::find($id);
        $payload['allowed'] = $row !== null
            && NewsRepository::canView($row, Auth::userId())
            && (Auth::capability('SUPERADMIN_ACCESS') || !NewsRepository::isInArchiveSubtree($row));
        return $payload;
    }
    if ($table === 'base_users' && $id > 0) {
        $payload['allowed'] = Auth::can('core.users');
        return $payload;
    }
    if ($table === 'base_products' && $id > 0) {
        $payload['allowed'] = Auth::can('catalog.edit') || Auth::can('catalog.view');
        return $payload;
    }
    if (($table === 'base_page_categories' || $table === 'base_promopages') && $id > 0) {
        $payload['allowed'] = Auth::can('sites.edit') || Auth::can('sites.view');
        return $payload;
    }
    return $payload;
});

EventBus::on('core.news_item.section', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $row = $payload['row'] ?? null;
    if (!is_array($row) || !empty($payload['is_folder'])) {
        return $payload;
    }
    // Articles are the KB type; tickets/contracts keep their own flows.
    if ((int)($row['TYPE'] ?? -1) !== 1) {
        return $payload;
    }
    $id = (int)($row['ID'] ?? 0);
    if ($id < 1 || !MediaAcl::canAccessOwner('base_news', $id)) {
        return $payload;
    }
    Assets::need('media');
    $attachments = MediaAttachmentsRepository::listForOwner('base_news', $id);
    $unmet = [];
    $ownerTable = 'base_news';
    $ownerId = $id;
    $retPath = '/news/' . $id;
    $panelTitleKey = 'media.panel.title_news';
    $panelEmptyKey = 'media.panel.empty_news';
    ob_start();
    require base_path('modules/media/views/_panel.php');
    $html = (string)ob_get_clean();
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('procedures.edit.sections', static function (array $payload): array {
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    $id = (int)($payload['id'] ?? $row['id'] ?? 0);
    if ($id < 1) {
        return $payload;
    }
    Assets::need('media');
    $attachments = MediaAttachmentsRepository::listForOwner('base_procedures', $id);
    $unmet = MediaGate::unmetForProcedure($row);
    ob_start();
    $attachments = $attachments;
    $unmet = $unmet;
    require base_path('modules/media/views/_panel.php');
    $html = (string)ob_get_clean();
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('procedures.type_edit.sections', static function (array $payload): array {
    $id = (int)($payload['id'] ?? 0);
    $isNew = !empty($payload['is_new']);
    if ($isNew || $id < 1) {
        return $payload;
    }
    if (!Auth::capability('SUPERADMIN_ACCESS') && !Auth::can('procedures.types')) {
        return $payload;
    }
    Assets::need('media');
    $items = MediaRequirementsRepository::listForScope('base_procedure_types', $id, false);
    $scope_table = 'base_procedure_types';
    $scope_id = $id;
    $ret = '/procedure-types/' . $id . '/edit';
    ob_start();
    echo '<fieldset><legend>' . te('media.req.title') . '</legend>';
    require base_path('modules/media/views/_requirements_form.php');
    echo '</fieldset>';
    $html = (string)ob_get_clean();
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('catalog.product_edit.sections', static function (array $payload): array {
    $id = (int)($payload['product_id'] ?? 0);
    if ($id < 1 || !empty($payload['is_new'])) {
        return $payload;
    }
    if (!Auth::capability('SUPERADMIN_ACCESS') && !Auth::can('catalog.edit')) {
        return $payload;
    }
    Assets::need('media');
    $items = MediaRequirementsRepository::listForScope('base_products', $id, false);
    $scope_table = 'base_products';
    $scope_id = $id;
    $ret = '/products/' . $id . '/edit';
    ob_start();
    echo '<fieldset><legend>' . te('media.req.title') . '</legend>';
    require base_path('modules/media/views/_requirements_form.php');
    echo '</fieldset>';
    $html = (string)ob_get_clean();
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('disk.usage.roots', static function (array $payload): array {
    if (!class_exists('DiskUsage', false)) {
        return $payload;
    }
    return DiskUsage::appendRoot($payload, [
        'id' => 'var_media',
        'path' => MediaConfig::storageRoot(),
        'label_key' => 'media.disk.root',
        'hint_key' => 'media.disk.hint',
        'hint_href' => '',
    ]);
});
