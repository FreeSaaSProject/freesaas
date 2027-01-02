<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/UsersRepository.php';
require_once __DIR__ . '/lib/EdgeHostsAgentOps.php';
require_once __DIR__ . '/lib/EdgeHostsNotify.php';
EdgeHostsNotify::registerNotify();
require_once __DIR__ . '/lib/StatusesRepository.php';
require_once __DIR__ . '/lib/SystemRepository.php';
require_once __DIR__ . '/lib/SystemLogo.php';
require_once __DIR__ . '/lib/Breadcrumbs.php';
require_once __DIR__ . '/lib/UserPrefsRepository.php';
require_once __DIR__ . '/lib/HomeSplash.php';
require_once __DIR__ . '/lib/DashboardWidgets.php';
require_once __DIR__ . '/lib/MenuOrder.php';
require_once __DIR__ . '/lib/ModulesActivate.php';
require_once __DIR__ . '/lib/ModulesAdmin.php';
require_once __DIR__ . '/lib/CoreAdvisor.php';
require_once __DIR__ . '/lib/CoreSchemaLongJob.php';
require_once __DIR__ . '/lib/CoreUninstallLongJob.php';
require_once __DIR__ . '/lib/DiskUsage.php';

Assets::register('core', [
    'css' => ['home-splash.css'],
    'js' => ['home-splash.js'],
]);

// LongJob metadata for db hub (domain ticks stay in DbJobs; budgets in app/Db/*).
foreach (['dump', 'restore', 'fetch', 'diagnose', 'optimize', 'repair', 'check'] as $dbOp) {
    LongJob::register('db.' . $dbOp, [
        'module' => 'core',
        'permission' => 'core.db',
        'capability' => 'SUPERADMIN_ACCESS',
        'store_dir' => class_exists('DbFs', false) ? DbFs::jobsDir() : 'var/db_jobs',
        'defaults' => $dbOp === 'dump'
            ? ['tick_seconds' => 60]
            : ($dbOp === 'restore' ? ['tick_seconds' => 240] : []),
        'contexts' => [
            'ui' => $dbOp === 'restore' ? ['tick_seconds' => 25] : [],
            'cli' => $dbOp === 'restore' ? ['tick_seconds' => 240] : [],
        ],
        'agent' => [
            'mode' => 'blocking',
            'assistant' => false,
        ],
        'tick' => static function (array $job): array {
            return DbJobs::jobTick((string)$job['id']);
        },
        'on_cancel' => static function (array $job): array {
            return DbJobs::jobCancel((string)$job['id']);
        },
    ]);
}
unset($dbOp);

LongJob::register(CoreSchemaLongJob::TYPE, [
    'module' => 'core',
    'permission' => 'core.modules',
    'defaults' => ['tick_seconds' => 25],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 60],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [CoreSchemaLongJob::class, 'onStart'],
    'tick' => [CoreSchemaLongJob::class, 'tick'],
]);


LongJob::register(CoreUninstallLongJob::TYPE, [
    'module' => 'core',
    'capability' => 'SUPERADMIN_ACCESS',
    'defaults' => ['tick_seconds' => 25],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 60],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [CoreUninstallLongJob::class, 'onStart'],
    'tick' => [CoreUninstallLongJob::class, 'tick'],
    'on_cancel' => [CoreUninstallLongJob::class, 'onCancel'],
]);

LongJob::register(DiskUsage::LONGJOB_TYPE, [
    'module' => 'core',
    'permission' => 'core.db',
    'capability' => 'SUPERADMIN_ACCESS',
    'defaults' => ['tick_seconds' => 20],
    'contexts' => [
        'ui' => ['tick_seconds' => 20],
        'cli' => ['tick_seconds' => 60],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [DiskUsage::class, 'onStart'],
    'tick' => [DiskUsage::class, 'tick'],
]);
require_once __DIR__ . '/lib/PasswordRestoreBotPlugin.php';
require_once __DIR__ . '/lib/LoginLinksRepository.php';
require_once __DIR__ . '/lib/HelpDocs.php';
require_once __DIR__ . '/lib/CoreBiContrib.php';

EventBus::on('bi.datasets', [CoreBiContrib::class, 'onDatasets']);

// Shared rail groups (core.menu.group.*) — product modules register their own keys.
// Default order (×100): desktop → … → warehouse → dictionaries → site → team → settings last.
ModuleManager::registerMenuGroup('core.menu.group.desktop', 100, '/', '🏠');
ModuleManager::registerMenuGroup('core.menu.group.accounting', 700, null, '💵');
ModuleManager::registerMenuGroup('core.menu.group.finance', 800, null, '💰');
ModuleManager::registerMenuGroup('core.menu.group.warehouse', 1350, null, '📦');
ModuleManager::registerMenuGroup('core.menu.group.dictionaries', 1400, null, '📚');
ModuleManager::registerMenuGroup('core.menu.group.team', 1475, '/users', '👥');
// Data and information security (security journal/audit, backups, DB tools, import hub, agent log).
ModuleManager::registerMenuGroup('core.menu.group.data_security', 9800, '/security', '🛡️');
// Keep the system rail section last even if product modules use high weights.
ModuleManager::registerMenuGroup('core.menu.group.system', 9900, '/updates', '⚙️');

$pages = [
    '/login' => ['public' => true, 'methods' => ['GET', 'POST'], 'file' => 'login.php'],
    '/login/t/{token}' => ['public' => true, 'methods' => ['GET'], 'file' => 'login_token.php'],
    // Authenticated only — never gate logout on core.home (staff without it must still escape).
    '/logout' => ['methods' => ['POST'], 'handler' => 'logout'],

    '/' => ['permission' => 'core.home', 'methods' => ['GET'], 'file' => 'home.php'],
    '/splash/ack' => ['permission' => 'core.home', 'methods' => ['POST'], 'file' => 'splash_ack.php'],
    '/dashboard' => ['permission' => 'core.home', 'methods' => ['GET', 'POST'], 'file' => 'dashboard.php'],
    '/modules' => ['permission' => 'core.modules', 'methods' => ['GET', 'POST'], 'file' => 'modules.php'],
    '/modules/export/{id}' => ['permission' => 'core.modules', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET'], 'file' => 'modules_export.php'],
    '/modules/{id}' => ['permission' => 'core.modules', 'methods' => ['GET', 'POST'], 'file' => 'modules_detail.php'],
    '/modules/{id}/activate' => ['permission' => 'core.modules', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'modules_activate.php'],
    '/agent/packages/import' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/packages/export' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/db' => ['permission' => 'core.db', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'db.php'],
    '/db/schema/longjob' => ['permission' => 'core.modules', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['POST'], 'file' => 'schema_longjob.php'],
    '/disk' => ['permission' => 'core.db', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET'], 'file' => 'disk.php'],
    '/disk/longjob' => ['permission' => 'core.db', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['POST'], 'file' => 'disk_longjob.php'],
    '/agent/disk' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],

    '/modules/uninstall/longjob' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['POST'], 'file' => 'uninstall_longjob.php'],

    '/users' => ['permission' => 'core.users', 'methods' => ['GET', 'POST'], 'file' => 'users.php'],
    '/users/new' => ['permission' => 'core.users', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'user_edit.php'],
    // Own card allowed without core.users; page gates others.
    '/users/{id}' => ['methods' => ['GET', 'POST'], 'file' => 'user.php'],
    '/users/{id}/edit' => ['permission' => 'core.users', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'user_edit.php'],
    '/statuses' => ['permission' => 'core.statuses', 'methods' => ['GET'], 'file' => 'statuses.php'],
    '/statuses/new' => ['permission' => 'core.statuses', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'status_edit.php'],
    '/statuses/{id}/edit' => ['permission' => 'core.statuses', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'status_edit.php'],
    '/settings' => ['permission' => 'core.settings', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/locale' => ['public' => true, 'methods' => ['GET', 'POST'], 'file' => 'locale.php'],
    '/health' => ['public' => true, 'methods' => ['GET'], 'file' => 'health.php'],
    '/health/detail' => ['permission' => 'core.modules', 'methods' => ['GET'], 'file' => 'health_detail.php'],
    '/doctor' => ['permission' => 'core.modules', 'methods' => ['GET'], 'file' => 'doctor.php'],
    '/help' => ['permission' => 'core.home', 'methods' => ['GET'], 'file' => 'help_search.php'],
    '/help/{id}' => ['permission' => 'core.home', 'methods' => ['GET'], 'file' => 'help_get.php'],
    '/agent' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/bootstrap' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/bootstrap-from-backup' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/rescue' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],

    '/agent/system/status' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/modules' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/modules/prune-disabled' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/modules/{id}' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/modules/{id}/enable' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/modules/{id}/activate' => ['public' => true, 'methods' => ['GET', 'POST'], 'file' => 'agent_api.php'],
    '/agent/modules/{id}/install' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/modules/{id}/uninstall' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/modules/{id}/disable' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/modules/{id}/validate' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/validate' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/db' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/db/migrate' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/db/migrate/run' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/db/data-migrate' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/db/data-migrate/run' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/db/dump' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/db/dumps' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/db/dump/file' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/db/restore' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/db/dump/delete' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/db/check' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/db/repair' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/db/optimize' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/locale' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/locale/validate' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/health' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/doctor' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/i18n' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/update' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/update/check' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/update/apply' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/update/sources' => ['public' => true, 'methods' => ['GET', 'POST'], 'file' => 'agent_api.php'],
    '/agent/update/conflicts' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/update/resolve' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/update/trust' => ['public' => true, 'methods' => ['GET', 'POST'], 'file' => 'agent_api.php'],
    '/agent/secrets' => ['public' => true, 'methods' => ['GET'], 'file' => 'agent_api.php'],
    '/agent/secrets/seal' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/agent/secrets/unseal' => ['public' => true, 'methods' => ['POST'], 'file' => 'agent_api.php'],
    '/cron/tick' => [
        'public' => true,
        'methods' => ['POST', 'GET'],
        'file' => 'cron_tick.php',
    ],
    '/cron/status' => [
        'public' => true,
        'methods' => ['GET'],
        'file' => 'cron_status.php',
    ],
    '/cron' => [
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'cron.php',
    ],
    '/edge-hosts' => [
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'edge_hosts.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = $def['file'] ?? null;
    $handlerName = $def['handler'] ?? null;
    $route = [
        'module' => 'core',
        'methods' => $def['methods'] ?? ['GET'],
    ];
    if (!empty($def['public'])) {
        $route['public'] = true;
    }
    if (!empty($def['permission'])) {
        $route['permission'] = $def['permission'];
    }
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    if ($handlerName === 'logout') {
        $route['handler'] = static function (): void {
            Auth::logout();
            Auth::startSession();
            redirect('/login');
        };
    } else {
        $route['handler'] = static function () use ($file): void {
            require base_path('modules/core/pages/' . $file);
        };
    }
    ModuleManager::registerRoute($path, $route);
}

BulkActions::register('core_users', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'core.users.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return UsersRepository::deleteByIds($ids);
    },
]);
BulkActions::register('core_statuses', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'core.statuses.delete',
    'capability' => 'SUPERADMIN_ACCESS',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return StatusesRepository::deleteByIds($ids);
    },
]);
BulkActions::register('core_db_dumps', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'core.db',
    'capability' => 'SUPERADMIN_ACCESS',
    'confirm' => 'core.db.confirm_delete_dump_bulk',
    'id_type' => 'string',
    'run' => static function (array $files, array $params): array {
        $done = 0;
        $skipped = [];
        foreach ($files as $file) {
            $name = basename((string)$file);
            try {
                DbTools::deleteDump($name);
                $done++;
            } catch (Throwable $e) {
                $skipped[] = ['id' => $name, 'reason' => $e->getMessage()];
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    },
]);
EventBus::on('core.bulk.check_item', static function (array $payload): array {
    $listId = (string)($payload['list_id'] ?? '');
    $action = (string)($payload['action'] ?? '');
    if ($action !== 'delete') {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    if ($listId === 'core_users') {
        if (!empty($payload['blocked'])) {
            return $payload;
        }
        $reasons = UsersRepository::deleteBlockReasons($id);
        if ($reasons !== []) {
            $payload['blocked'] = true;
            $payload['reason'] = implode('; ', $reasons);
        }
        return $payload;
    }
    if ($listId === 'core_statuses') {
        $n = StatusesRepository::userCount($id);
        if ($n > 0) {
            $payload['blocked'] = true;
            $payload['reason'] = t('core.statuses.err.in_use_users', ['n' => $n]);
        }
    }
    return $payload;
});

EventBus::on('core.dashboard.catalog', static function ($catalog) {
    if (!is_array($catalog)) {
        $catalog = [];
    }
    $catalog[] = [
        'id' => 'core.command',
        'title' => t('core.widget.command.title'),
        'module' => 'core',
        'default_order' => 5,
        'default_on' => true,
    ];
    // Compact status cards first (same row), then full-width feed lists below.
    $catalog[] = [
        'id' => 'core.status',
        'title' => t('core.widget.platform.title'),
        'module' => 'core',
        'default_order' => 25,
        'default_on' => false,
    ];
    return $catalog;
});

EventBus::on('core.dashboard.widgets', static function ($widgets) {
    if (!is_array($widgets)) {
        $widgets = [];
    }

    if (DashboardWidgets::isEnabled('core.command')) {
        $commands = [];
        foreach (ModuleManager::menuItems() as $item) {
            $commands[] = [
                'path' => $item['path'],
                'title' => $item['title'],
                'group' => $item['group'],
            ];
        }
        // Nested emit so modules that boot before core (alpha order) can still replace HTML.
        $cmdPayload = EventBus::emit('core.dashboard.command_html', [
            'html' => View::capture('_widget_command', ['commands' => $commands], 'core'),
            'commands' => $commands,
        ]);
        $cmdHtml = is_array($cmdPayload)
            ? (string)($cmdPayload['html'] ?? '')
            : '';
        if ($cmdHtml === '') {
            $cmdHtml = View::capture('_widget_command', ['commands' => $commands], 'core');
        }
        $widgets[] = [
            'id' => 'core.command',
            'title' => '',
            'html' => $cmdHtml,
            'tone' => 'neutral',
            'size' => 'lg',
        ];
    }

    $users = 0;
    $ready = Database::tableExists('base_users');
    if ($ready) {
        try {
            $users = (int)Database::pdo()->query("SELECT COUNT(*) FROM base_users WHERE enabled='1'")->fetchColumn();
        } catch (Throwable $e) {
            $users = 0;
        }
    }
    $mods = ModuleManager::all();
    $enabled = 0;
    foreach ($mods as $m) {
        if (!empty($m['_enabled'])) {
            $enabled++;
        }
    }
    if (DashboardWidgets::isEnabled('core.status')) {
        $widgets[] = [
            'id' => 'core.status',
            'title' => t('core.widget.platform.title'),
            'body' => $ready
                ? t('core.widget.platform.body', ['users' => $users, 'enabled' => $enabled, 'total' => count($mods)])
                : t('core.widget.platform.missing'),
            'tone' => $ready ? 'ok' : 'warn',
            'href' => '/users',
            'size' => 'sm',
        ];
    }
    return $widgets;
});

EventBus::on('core.menu.collect', static function ($items) {
    if (!is_array($items)) {
        $items = [];
    }
    foreach (ModuleManager::menuItems() as $row) {
        $items[] = $row;
    }
    return $items;
});

PasswordRestoreBotPlugin::register();
EdgeHostsAgentOps::register();

// Recommendations: the platform reports its own state to the advisor (module may be absent).
EventBus::on('advisor.collect', [CoreAdvisor::class, 'collect']);
EventBus::on('advisor.deep_steps', [CoreAdvisor::class, 'deepSteps']);

EventBus::on('core.entity_link', static function ($p) {
    if (!is_array($p) || !empty($p['path'])) {
        return $p;
    }
    $id = (int)($p['entity_id'] ?? 0);
    if ($id < 1 || ($p['module'] ?? '') !== 'core') {
        return $p;
    }
    $entity = (string)($p['entity'] ?? '');
    if ($entity === 'user') {
        $p['path'] = '/users/' . $id;
    }
    return $p;
});

EventBus::on('activity.infer_target', static function ($p) {
    if (!is_array($p) || ($p['module'] ?? '') !== 'core') {
        return $p;
    }
    $pattern = (string)($p['pattern'] ?? '');
    if (strpos($pattern, '/users') === 0) {
        $p['entity'] = 'user';
    } elseif (strpos($pattern, '/statuses') === 0) {
        $p['entity'] = 'status';
    }
    return $p;
});
EventBus::on('activity.list_target', static function ($p) {
    if (!is_array($p) || (($p['module'] ?? '') !== '' && ($p['entity'] ?? '') !== '')) {
        return $p;
    }
    $list = (string)($p['list_id'] ?? '');
    if ($list === 'core_users') {
        $p['module'] = 'core';
        $p['entity'] = 'user';
    } elseif ($list === 'core_statuses') {
        $p['module'] = 'core';
        $p['entity'] = 'status';
    }
    return $p;
});
