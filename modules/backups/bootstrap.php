<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/BackupConfig.php';
require_once __DIR__ . '/lib/BackupErrors.php';
require_once __DIR__ . '/lib/BackupRepository.php';
require_once __DIR__ . '/lib/BackupTarget.php';
require_once __DIR__ . '/lib/BackupFtpTarget.php';
require_once __DIR__ . '/lib/BackupTarWriter.php';
require_once __DIR__ . '/lib/BackupCrypto.php';
require_once __DIR__ . '/lib/BackupSources.php';
require_once __DIR__ . '/lib/BackupsNotifyProvider.php';
require_once __DIR__ . '/lib/BackupNotify.php';
require_once __DIR__ . '/lib/BackupsAdvisor.php';

BackupsNotifyProvider::register();
require_once __DIR__ . '/lib/BackupRunner.php';
require_once __DIR__ . '/lib/BackupRestore.php';
require_once __DIR__ . '/lib/BackupDoctor.php';
require_once __DIR__ . '/lib/BackupCdc.php';
require_once __DIR__ . '/lib/BackupStandby.php';
require_once __DIR__ . '/lib/BackupReplica.php';
require_once __DIR__ . '/lib/BackupReplicaLongJob.php';
require_once __DIR__ . '/lib/BackupRunLongJob.php';
require_once __DIR__ . '/lib/BackupCdcLongJob.php';
require_once __DIR__ . '/lib/BackupAgentOps.php';
require_once __DIR__ . '/lib/BackupsCli.php';

Assets::register('backups', [
    'css' => ['backups.css'],
    'js' => ['backups.js'],
]);

// Replica check = LongJob store. Pull domain state stays in BackupReplica (replica-job.json);
// UI pumps /backups/replica/tick with tick_token after wipe. Budgets stay module-owned.
LongJob::register(BackupReplicaLongJob::TYPE_CHECK, [
    'module' => 'backups',
    'permission' => 'backups.manage',
    'capability' => 'SUPERADMIN_ACCESS',
    'defaults' => ['tick_seconds' => 25],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 60],
    ],
    'agent' => ['mode' => 'blocking', 'assistant' => false],
    'on_start' => [BackupReplicaLongJob::class, 'checkOnStart'],
    'tick' => [BackupReplicaLongJob::class, 'checkTick'],
]);
LongJob::register(BackupReplicaLongJob::TYPE_PULL, [
    'module' => 'backups',
    'permission' => 'backups.manage',
    'capability' => 'SUPERADMIN_ACCESS',
    'defaults' => ['tick_seconds' => BackupReplica::BUDGET_SEC],
    'contexts' => [
        'ui' => ['tick_seconds' => 20],
        'cron' => ['tick_seconds' => BackupReplica::BUDGET_SEC],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [BackupReplicaLongJob::class, 'pullOnStart'],
    'tick' => [BackupReplicaLongJob::class, 'pullTick'],
]);
LongJob::register(BackupRunLongJob::TYPE, [
    'module' => 'backups',
    'permission' => 'backups.manage',
    'defaults' => ['tick_seconds' => BackupRunner::BUDGET_SEC],
    'contexts' => [
        'ui' => ['tick_seconds' => 20],
        'cron' => ['tick_seconds' => BackupRunner::BUDGET_SEC],
        'cli' => ['tick_seconds' => BackupRunner::LIGHT_WALL_SEC],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
]);
LongJob::register(BackupCdcLongJob::TYPE_INSTALL, [
    'module' => 'backups',
    'permission' => 'backups.manage',
    'capability' => 'SUPERADMIN_ACCESS',
    'defaults' => ['tick_seconds' => 25],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 60],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [BackupCdcLongJob::class, 'installOnStart'],
    'tick' => [BackupCdcLongJob::class, 'installTick'],
]);
LongJob::register(BackupCdcLongJob::TYPE_UNINSTALL, [
    'module' => 'backups',
    'permission' => 'backups.manage',
    'capability' => 'SUPERADMIN_ACCESS',
    'defaults' => ['tick_seconds' => 25],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 60],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [BackupCdcLongJob::class, 'uninstallOnStart'],
    'tick' => [BackupCdcLongJob::class, 'uninstallTick'],
]);

$pages = [
    '/backups' => ['permission' => 'backups.view', 'methods' => ['GET'], 'file' => 'list.php'],
    '/backups/run' => ['permission' => 'backups.manage', 'methods' => ['POST'], 'file' => 'run.php'],
    '/backups/cancel' => ['permission' => 'backups.manage', 'methods' => ['POST'], 'file' => 'cancel.php'],
    '/backups/incr/resume' => ['permission' => 'backups.manage', 'methods' => ['POST'], 'file' => 'incr_resume.php'],
    '/backups/remote' => ['permission' => 'backups.view', 'methods' => ['GET'], 'file' => 'remote.php'],
    '/backups/notify/test' => ['permission' => 'backups.manage', 'methods' => ['POST'], 'file' => 'notify_test.php'],
    '/backups/check' => [
        'permission' => 'backups.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'check.php',
    ],
    '/backups/settings' => [
        'permission' => 'backups.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'settings.php',
    ],
    '/backups/cdc/longjob' => [
        'permission' => 'backups.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['POST'],
        'file' => 'cdc_longjob.php',
    ],
    '/backups/restore' => [
        'permission' => 'backups.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'restore.php',
    ],
    '/backups/replica' => [
        'permission' => 'backups.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'replica.php',
    ],
];
foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $opts = [
        'module' => 'backups',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/backups/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $opts['capability'] = $def['capability'];
    }
    ModuleManager::registerRoute($path, $opts);
}

// After wipe the session user no longer exists — ticks continue with job tick_token only.
ModuleManager::registerRoute('/backups/replica/tick', [
    'module' => 'backups',
    'methods' => ['POST'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/backups/pages/replica_tick.php');
    },
]);

BackupAgentOps::register();
BackupsCli::register();

Cron::register('backups.tick', [
    'module' => 'backups',
    'label' => 'backups.cron.tick',
    // 1 min while a run is in progress — shared hosting still advances via /cron/tick.
    'every' => 1,
    'standby' => 'active',
    'handler' => static function (): array {
        $replica = BackupReplica::cronAdvance();
        if ((int)($replica['processed'] ?? 0) > 0) {
            return $replica;
        }
        return BackupRunner::cronTick();
    },
]);

Cron::register('backups.cdc_refresh', [
    'module' => 'backups',
    'label' => 'backups.cron.cdc_refresh',
    'daily_at' => '04:15',
    'standby' => 'active',
    'handler' => static function (): array {
        if (!BackupConfig::cdcEnabled()) {
            return ['ok' => true, 'processed' => 0, 'message' => 'cdc_off'];
        }
        $r = BackupCdc::install();
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['triggers'] ?? 0),
            'message' => 'tables=' . (int)($r['tables'] ?? 0),
            'errors' => $r['errors'] ?? [],
        ];
    },
]);

Cron::register('backups.standby_health', [
    'module' => 'backups',
    'label' => 'backups.cron.standby_health',
    'every' => 5,
    'standby' => 'always',
    'handler' => static function (): array {
        return BackupStandby::healthProbe();
    },
]);

// Passive PC insurance when workers plugin is off — host still needs /cron/tick or CLI cron tick.
Cron::register('backups.standby_sync', [
    'module' => 'backups',
    'label' => 'backups.cron.standby_sync',
    'every' => 15,
    'standby' => 'passive',
    'handler' => static function (): array {
        if (!StandbyMode::isPassive()) {
            return [
                'ok' => true,
                'processed' => 0,
                'message' => StandbyMode::isActive() ? 'standby_active_no_pull' : 'not_standby',
            ];
        }
        $r = BackupStandby::sync(true);
        $applied = is_array($r['applied'] ?? null) ? $r['applied'] : [];
        return [
            'ok' => !empty($r['ok']),
            'processed' => count($applied),
            'message' => (string)($r['error'] ?? $r['message'] ?? 'synced'),
            'errors' => is_array($r['errors'] ?? null) ? $r['errors'] : [],
        ];
    },
]);

EventBus::on('disk.usage.roots', static function (array $payload): array {
    if (!class_exists('DiskUsage', false)) {
        return $payload;
    }
    return DiskUsage::appendRoot($payload, [
        'id' => 'var_backups',
        'rel' => 'var/backups',
        'label_key' => 'backups.disk.root',
        'hint_key' => 'backups.disk.hint',
        'hint_href' => '/backups',
    ]);
});

EventBus::on('core.notices.collect', static function ($notices) {
    return BackupNotify::collectNotices($notices);
});

EventBus::on('backups.sources', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    // Own sources already seeded by BackupSources::catalog(); keep passthrough.
    return $payload;
});

// Recommendations: backups reports its own protection state to the advisor.
EventBus::on('advisor.collect', [BackupsAdvisor::class, 'collect']);
EventBus::on('advisor.deep_steps', [BackupsAdvisor::class, 'deepSteps']);
