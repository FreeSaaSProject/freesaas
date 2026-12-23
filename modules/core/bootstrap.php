<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/NewsRepository.php';
require_once __DIR__ . '/lib/NewsStatusesRepository.php';
require_once __DIR__ . '/lib/NewsChecklistRepository.php';
require_once __DIR__ . '/lib/NewsLogsRepository.php';
require_once __DIR__ . '/lib/UsersRepository.php';
require_once __DIR__ . '/lib/EdgeHostsAgentOps.php';
require_once __DIR__ . '/lib/EdgeHostsNotify.php';
EdgeHostsNotify::registerNotify();
require_once __DIR__ . '/lib/StatusesRepository.php';
require_once __DIR__ . '/lib/SystemRepository.php';
require_once __DIR__ . '/lib/SystemLogo.php';
require_once __DIR__ . '/lib/LikesRepository.php';
require_once __DIR__ . '/lib/NoticesRepository.php';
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
require_once __DIR__ . '/lib/MyTasksHabits.php';
require_once __DIR__ . '/lib/MyTasksHabitsBot.php';
require_once __DIR__ . '/lib/NewsBotPlugin.php';
require_once __DIR__ . '/lib/PasswordRestoreBotPlugin.php';
require_once __DIR__ . '/lib/LoginLinksRepository.php';
require_once __DIR__ . '/lib/HelpDocs.php';
require_once __DIR__ . '/lib/CoreBiContrib.php';

EventBus::on('bi.datasets', [CoreBiContrib::class, 'onDatasets']);

// Shared rail groups (core.menu.group.*) — product modules register their own keys.
// Default order (×100): desktop → … → warehouse → dictionaries → site → team → settings last.
ModuleManager::registerMenuGroup('core.menu.group.desktop', 100, '/', '🏠');
ModuleManager::registerMenuGroup('core.menu.group.accounting', 700, '/payments', '💵');
ModuleManager::registerMenuGroup('core.menu.group.finance', 800, '/ledger/moves', '💰');
ModuleManager::registerMenuGroup('core.menu.group.warehouse', 1350, null, '📦');
ModuleManager::registerMenuGroup('core.menu.group.dictionaries', 1400, '/catalog', '📚');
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
    '/likes/mark-viewed' => ['permission' => 'core.home', 'methods' => ['POST'], 'file' => 'likes_mark_viewed.php'],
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
    '/news' => ['permission' => 'core.news', 'methods' => ['GET'], 'file' => 'news.php'],
    '/news/new' => ['permission' => 'core.news', 'methods' => ['GET', 'POST'], 'file' => 'news_edit.php'],
    '/news-statuses' => ['permission' => 'core.news_statuses', 'methods' => ['GET'], 'file' => 'news_statuses.php'],
    '/news-statuses/new' => ['permission' => 'core.news_statuses', 'methods' => ['GET', 'POST'], 'file' => 'news_status_edit.php'],
    '/news-statuses/{id}/edit' => ['permission' => 'core.news_statuses', 'methods' => ['GET', 'POST'], 'file' => 'news_status_edit.php'],
    '/news/{id}' => ['permission' => 'core.news', 'methods' => ['GET', 'POST'], 'file' => 'news_item.php'],
    '/news/{id}/edit' => ['permission' => 'core.news', 'methods' => ['GET', 'POST'], 'file' => 'news_edit.php'],
    '/core/jobs/habits-reminders' => [
        'public' => true,
        'methods' => ['POST', 'GET'],
        'file' => 'jobs_habits_reminders.php',
    ],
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
    '/ops/access-extend' => [
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'access_extend.php',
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

Cron::register('habits.reminders', [
    'module' => 'core',
    'label' => 'core.cron.job.habits_reminders',
    'every' => 5,
    'handler' => static function (): array {
        $r = MyTasksHabits::cronSendDueReminders(false);
        return [
            'ok' => true,
            'processed' => (int)($r['sent'] ?? 0),
            'message' => (string)($r['log'] ?? ''),
            'ymd' => (string)($r['ymd'] ?? ''),
            'checked' => (int)($r['checked'] ?? 0),
            'sent' => (int)($r['sent'] ?? 0),
        ];
    },
]);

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
    $catalog[] = [
        'id' => 'core.likes',
        'title' => t('core.widget.likes.title'),
        'module' => 'core',
        'default_order' => 15,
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
    $catalog[] = [
        'id' => 'core.tickets',
        'title' => t('core.widget.tickets.title'),
        'module' => 'core',
        'default_order' => 30,
        'default_on' => true,
    ];
    if (Auth::can('core.news') && Database::tableExists('base_news')) {
        $feedOrder = 40;
        foreach (NewsRepository::typeTabs() as $tab) {
            $tid = (int)$tab['id'];
            $catalog[] = [
                'id' => 'core.feed.' . $tid,
                'title' => (string)$tab['label'],
                'module' => 'core',
                'default_order' => $feedOrder,
                'default_on' => true,
                'settings' => DashboardWidgets::limitSettingSchema(8, 1, 40),
            ];
            $feedOrder += 5;
        }
    }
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

    if (DashboardWidgets::isEnabled('core.likes') && Database::tableExists('base_likes')) {
        $likeUid = Auth::userId();
        $likeGroups = $likeUid > 0 ? LikesRepository::groupedUnviewedForAuthor($likeUid, 30) : [];
        if ($likeGroups !== []) {
            $widgets[] = [
                'id' => 'core.likes',
                'title' => t('core.widget.likes.title'),
                'html' => View::capture('_widget_likes', [
                    'groups' => $likeGroups,
                    'beforeTs' => time() + 1,
                ], 'core'),
                'tone' => 'neutral',
                'size' => 'lg',
            ];
        }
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
    $newsOpen = 0;
    if (Database::tableExists('base_news')) {
        try {
            $newsOpen = (int)Database::pdo()->query(
                'SELECT COUNT(*) FROM base_news WHERE DISABLED=0 AND HAS_CHILDREN=0 AND TYPE=2 AND STATUS=1'
            )->fetchColumn();
        } catch (Throwable $e) {
            $newsOpen = 0;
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
    if (DashboardWidgets::isEnabled('core.tickets')) {
        $widgets[] = [
            'id' => 'core.tickets',
            'title' => t('core.widget.tickets.title'),
            'body' => t('core.widget.tickets.body', ['n' => $newsOpen]),
            'tone' => $newsOpen > 0 ? 'warn' : 'ok',
            'href' => '/news?type=2&status=1',
            'size' => 'sm',
        ];
    }

    if (Auth::can('core.news') && Database::tableExists('base_news')) {
        $uid = Auth::userId();
        $statuses = NewsRepository::statuses();
        foreach (NewsRepository::typeTabs() as $tab) {
            $tid = (int)$tab['id'];
            $wid = 'core.feed.' . $tid;
            if (!DashboardWidgets::isEnabled($wid)) {
                continue;
            }
            $limit = (int)DashboardWidgets::setting($wid, 'limit', 8);
            if ($limit < 1) {
                $limit = 8;
            }
            if (class_exists('StageTiming', false)) {
                StageTiming::mark('Home: feed type ' . $tid);
            }
            $showingUnread = false;
            $folders = [];
            $result = ['items' => []];
            // Types 1–3: prefer unread leaves when any exist; else root items + folders.
            if ($tid >= 1 && $tid <= 3) {
                $unreadResult = NewsRepository::list([
                    'type' => $tid,
                    'unread' => true,
                    'limit' => $limit,
                    'user_id' => $uid,
                ]);
                if (!empty($unreadResult['items'])) {
                    $result = $unreadResult;
                    $showingUnread = true;
                }
            }
            if (!$showingUnread) {
                $result = NewsRepository::list([
                    'type' => $tid,
                    'limit' => $limit,
                    'user_id' => $uid,
                ]);
                $folders = is_array($result['folders'] ?? null) ? $result['folders'] : [];
            }
            $ids = [];
            foreach ($result['items'] as $n) {
                $ids[] = (int)$n['ID'];
            }
            $feedChipsPayload = EventBus::emit('core.news.feed_chips', [
                'ids' => $ids,
                'chips' => [],
            ]);
            $feedChips = is_array($feedChipsPayload) && is_array($feedChipsPayload['chips'] ?? null)
                ? $feedChipsPayload['chips']
                : [];
            $listHref = '/news?type=' . $tid . ($showingUnread ? '&unread=1' : '');
            $html = View::capture('_widget_feed', [
                'type' => $tid,
                'label' => (string)$tab['label'],
                'listHref' => $listHref,
                'add' => $tab['add'] ?? null,
                'addType' => $tab['addType'] ?? null,
                'items' => $result['items'],
                'folders' => $folders,
                'statuses' => $statuses,
                'commentCounts' => NewsRepository::commentCounts($ids),
                'viewerCounts' => NewsRepository::viewerCounts($ids),
                'checklistProgress' => class_exists('NewsChecklistRepository', false)
                    ? NewsChecklistRepository::progressBatch($ids)
                    : [],
                'feedChips' => $feedChips,
            ], 'core');
            $widgets[] = [
                'id' => $wid,
                // Title rendered inside _widget_feed as a link (avoid duplicate <h2>).
                'title' => '',
                'html' => $html,
                'tone' => 'neutral',
                // Rendered in .widgets-feeds band — side-by-side when width allows.
                'size' => 'md',
            ];
        }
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

EventBus::on('core.notices.collect', static function ($notices) {
    if (!is_array($notices)) {
        $notices = [];
    }
    if (!Auth::check() || !Auth::can('core.news')) {
        return $notices;
    }
    foreach (NoticesRepository::newsNotices(Auth::userId()) as $n) {
        $notices[] = $n;
    }
    return $notices;
});

EventBus::on('comments.form.ticket_controls', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (empty($payload['is_ticket']) || empty($payload['can_manage'])) {
        return $payload;
    }
    $row = $payload['row'] ?? [];
    if (!is_array($row)) {
        $row = [];
    }
    $statuses = is_array($payload['statuses'] ?? null) ? $payload['statuses'] : [];
    $status = is_array($payload['status'] ?? null) ? $payload['status'] : null;
    $respIds = is_array($payload['resp_ids'] ?? null) ? $payload['resp_ids'] : [];
    $staff = is_array($payload['staff'] ?? null) ? $payload['staff'] : [];
    $contractLocked = !empty($payload['contract_locked']);
    $hasDeadline = !empty($payload['has_deadline']);
    $deadlineVal = $hasDeadline ? e(date('Y-m-d', (int)$row['DT_DEADLINE'])) : '';
    $curatorSelected = (int)($row['ID_CURATOR'] ?? 0);

    $statusOpts = '<option value="-1">' . te('core.ticket.no_change', ['status' => (string)($status['NAME'] ?? (string)($row['STATUS'] ?? ''))]) . '</option>';
    foreach ($statuses as $sid => $st) {
        $statusOpts .= '<option value="' . (int)$sid . '">' . e((string)$st['NAME']) . '</option>';
    }

    $curatorOpts = '<option value="0">—</option>';
    foreach ($staff as $u) {
        $sel = $curatorSelected === (int)$u['id'] ? ' selected' : '';
        $curatorOpts .= '<option value="' . (int)$u['id'] . '"' . $sel . '>'
            . e(($u['name'] ?: $u['login'])) . '</option>';
    }

    $respChecks = '';
    $respChips = '';
    foreach ($staff as $u) {
        $uidStaff = (int)$u['id'];
        $isOn = in_array($uidStaff, $respIds, true);
        $checked = $isOn ? ' checked' : '';
        $disabled = $contractLocked ? ' disabled' : '';
        $badge = UsersRepository::badgeHtml($uidStaff, false);
        $label = e(($u['name'] ?: $u['login']));
        $badgeAttr = htmlspecialchars($badge, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $respChecks .= '<label class="check ticket-resp-option">'
            . '<input type="checkbox" name="users_resp[]" value="' . $uidStaff . '"'
            . $checked . $disabled
            . ' data-ticket-resp-cb'
            . ' data-resp-badge="' . $badgeAttr . '">'
            . $badge
            . '<span>' . $label . '</span>'
            . '</label>';
        if ($isOn) {
            $respChips .= '<span class="ticket-resp-chip" data-resp-id="' . $uidStaff . '">'
                . $badge
                . '</span>';
        }
    }
    $respNone = te('core.ticket.resp_none');
    if ($respChips === '') {
        $respChips = '<span class="muted ticket-resp-empty">' . e($respNone) . '</span>';
    }

    $lockNote = $contractLocked
        ? '<p class="flash flash-warn ticket-lock-note">' . te('core.ticket.contract_locked') . '</p>'
        : '';
    $lblStatus = te('core.ticket.status');
    $lblDeadline = te('core.ticket.deadline');
    $lblCurator = te('core.ticket.curator');
    $lblResp = te('core.ticket.responsible');
    $lblChange = te('core.ticket.resp_change');
    $lblDone = te('core.ticket.resp_done');
    $lblDlg = te('core.ticket.resp_dialog');
    $respNoneAttr = e($respNone);
    $selectDisabled = $contractLocked ? ' disabled' : '';
    $respPresent = $contractLocked ? '0' : '1';
    $changeBtn = $contractLocked
        ? ''
        : '<button type="button" class="btn-secondary btn-sm" data-ticket-resp-open>'
            . $lblChange . '</button>';

    $execHtml = '';
    $uidEditor = (int)($payload['uid'] ?? 0);
    $respForGate = is_array($payload['resp_ids'] ?? null) ? $payload['resp_ids'] : $respIds;
    $showTaskTime = !empty($payload['show_task_time']);
    if (!$showTaskTime && class_exists('GcalConfig', false)) {
        $showTaskTime = GcalConfig::showTaskTimeFields($uidEditor, array_map('intval', $respForGate));
    }
    if ($showTaskTime && !$contractLocked) {
        $startline = (int)($row['DT_STARTLINE'] ?? 0);
        $timeSec = (int)($row['TIME_SEC'] ?? 0);
        $allowParallel = (int)($row['ALLOW_PARALLEL'] ?? ($timeSec > 0 ? 0 : 1));
        $execDayTs = $startline > 0 ? $startline : 0;
        $includeDate = true;
        $disabled = false;
        $showParallel = true;
        $dateFieldName = 'TASK_EXEC_DATE';
        $compactLabels = true;
        ob_start();
        require base_path('modules/core/views/_task_time_fields.php');
        $fields = (string)ob_get_clean();
        $execHtml = '<div class="ticket-controls-row ticket-exec-row">' . $fields . '</div>';
    }

    // Checkboxes stay in the comment form (dialog is a child of ticket-controls → form)
    // so users_resp[] always posts with the submit. Locked: present=0 → prepare_add skips.
    $payload['html'] = <<<HTML
<div class="ticket-controls" data-ticket-controls>
  {$lockNote}
  <div class="ticket-controls-row">
    <label class="ticket-field">
      <span class="ticket-field-label">{$lblStatus}</span>
      <select name="new_status" class="ticket-select">{$statusOpts}</select>
    </label>
    <label class="ticket-field">
      <span class="ticket-field-label">{$lblDeadline}</span>
      <input type="date" name="ticket_deadline" value="{$deadlineVal}">
    </label>
    <label class="ticket-field">
      <span class="ticket-field-label">{$lblCurator}</span>
      <select name="id_curator" class="ticket-select"{$selectDisabled}>{$curatorOpts}</select>
    </label>
  </div>
  {$execHtml}
  <div class="ticket-resp" data-ticket-resp>
    <input type="hidden" name="users_resp_present" value="{$respPresent}">
    <div class="ticket-resp-summary">
      <span class="ticket-field-label">{$lblResp}</span>
      <div class="ticket-resp-chips" data-ticket-resp-chips data-empty="{$respNoneAttr}">{$respChips}</div>
      {$changeBtn}
    </div>
    <dialog class="ticket-resp-dialog" data-ticket-resp-dialog>
      <div class="ticket-resp-dialog-bar">
        <strong>{$lblDlg}</strong>
        <button type="button" class="btn-secondary btn-sm" data-ticket-resp-close>{$lblDone}</button>
      </div>
      <div class="ticket-resp-checks" data-ticket-resp-list>{$respChecks}</div>
    </dialog>
  </div>
</div>
HTML;
    return $payload;
});

EventBus::on('comments.prepare_add', static function ($payload) {
    if (!is_array($payload) || !empty($payload['error'])) {
        return $payload;
    }
    $row = $payload['row'] ?? null;
    $post = $payload['post'] ?? null;
    $uid = (int)($payload['uid'] ?? 0);
    $id = (int)($payload['id'] ?? 0);
    if (!is_array($row) || !is_array($post) || $uid < 1 || $id < 1) {
        return $payload;
    }
    if ((int)$row['TYPE'] !== 2) {
        return $payload;
    }

    $text = (string)($payload['text'] ?? '');
    $statusUp = !empty($payload['status_up']);
    $updates = [];
    $changeParts = [];
    $userText = trim($text);

    if (NewsRepository::canManageTicket($row, $uid)) {
        $newStatus = isset($post['new_status']) ? (int)$post['new_status'] : -1;
        if ($newStatus >= 0 && $newStatus !== (int)$row['STATUS']) {
            $updates['STATUS'] = $newStatus;
            $statusUp = true;
            $label = NewsRepository::statuses()[$newStatus]['NAME'] ?? ('#' . $newStatus);
            $changeParts[] = 'Статус → ' . $label;
        }
        $dl = trim((string)($post['ticket_deadline'] ?? ''));
        if ($dl !== '') {
            $ts = NewsRepository::deadlineFromDate($dl, (int)$row['DT_DEADLINE']);
            if ($ts && $ts !== (int)$row['DT_DEADLINE']) {
                $updates['DT_DEADLINE'] = $ts;
                $statusUp = true;
                $changeParts[] = 'ДЛ → ' . date('d.m.Y', $ts);
            }
        }
        if (!empty($post['users_resp_present'])) {
            $respIdsPost = [];
            if (isset($post['users_resp']) && is_array($post['users_resp'])) {
                $respIdsPost = array_values(array_filter(array_map('intval', $post['users_resp'])));
            }
            $respStr = $respIdsPost ? '#' . implode('#,#', $respIdsPost) . '#' : '';
            if ($respStr !== (string)$row['USERS_RESP']) {
                $updates['USERS_RESP'] = $respStr;
                $statusUp = true;
                $olLabel = $respIdsPost ? UsersRepository::acronymsList($respIdsPost) : 'откл.';
                $changeParts[] = 'ОЛ → ' . $olLabel;
            }
        }
        $curator = isset($post['id_curator']) ? (int)$post['id_curator'] : -1;
        if ($curator >= 0 && $curator !== (int)$row['ID_CURATOR']) {
            $updates['ID_CURATOR'] = $curator;
            $statusUp = true;
            $curLabel = $curator > 0 ? UsersRepository::acronymsList([$curator]) : 'откл.';
            if ($curLabel === '') {
                $curLabel = 'откл.';
            }
            $changeParts[] = 'Куратор → ' . $curLabel;
        }

        $respGate = NewsRepository::parseUserList((string)(
            array_key_exists('USERS_RESP', $updates)
                ? (string)$updates['USERS_RESP']
                : (string)($row['USERS_RESP'] ?? '')
        ));
        $canTaskTime = class_exists('GcalConfig', false)
            && GcalConfig::showTaskTimeFields($uid, $respGate);
        if ($canTaskTime) {
            $timeChange = NewsRepository::taskTimeChangeFromPost($post, $row);
            if (!empty($timeChange['changed']) && is_array($timeChange['patch'] ?? null)) {
                foreach ($timeChange['patch'] as $k => $v) {
                    $updates[$k] = $v;
                }
                $statusUp = true;
                if ((string)($timeChange['summary'] ?? '') !== '') {
                    $changeParts[] = (string)$timeChange['summary'];
                }
            }
        }
    }

    if ($changeParts) {
        $summary = implode('; ', $changeParts);
        $text = $userText === '' ? $summary : ($summary . "\n" . $userText);
    }
    if ($updates) {
        NewsRepository::update($id, $updates, $uid);
        $payload['row'] = NewsRepository::find($id) ?: $row;
    }
    $payload['text'] = $text;
    $payload['status_up'] = $statusUp;
    return $payload;
});

NewsBotPlugin::register();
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
    if ($entity === 'ticket' || $entity === 'news') {
        $p['path'] = '/news/' . $id;
    } elseif ($entity === 'user') {
        $p['path'] = '/users/' . $id;
    }
    return $p;
});

EventBus::on('activity.infer_target', static function ($p) {
    if (!is_array($p) || ($p['module'] ?? '') !== 'core') {
        return $p;
    }
    $pattern = (string)($p['pattern'] ?? '');
    if (strpos($pattern, '/news-statuses') === 0) {
        return $p;
    }
    if (strpos($pattern, '/news') === 0) {
        $p['entity'] = 'ticket';
    } elseif (strpos($pattern, '/users') === 0) {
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
