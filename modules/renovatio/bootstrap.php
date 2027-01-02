<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/RenovatioConfig.php';
require_once __DIR__ . '/lib/RenovatioJobsAuth.php';
require_once __DIR__ . '/lib/RenovatioSyncContext.php';
require_once __DIR__ . '/lib/RenovatioIdMapRepository.php';
require_once __DIR__ . '/lib/RenovatioSyncStateRepository.php';
require_once __DIR__ . '/lib/RenovatioOutboxRepository.php';
require_once __DIR__ . '/lib/RenovatioFields.php';
require_once __DIR__ . '/lib/RenovatioMockTransport.php';
require_once __DIR__ . '/lib/RenovatioLiveTransport.php';
require_once __DIR__ . '/lib/RenovatioApiClient.php';
require_once __DIR__ . '/lib/RenovatioImportHub.php';
require_once __DIR__ . '/lib/RenovatioRefsImporter.php';
require_once __DIR__ . '/lib/RenovatioClientsImporter.php';
require_once __DIR__ . '/lib/RenovatioScheduleImporter.php';
require_once __DIR__ . '/lib/RenovatioWorkweeksImporter.php';
require_once __DIR__ . '/lib/RenovatioPaymentsImporter.php';
require_once __DIR__ . '/lib/RenovatioOutboxPusher.php';
require_once __DIR__ . '/lib/RenovatioOutboxListener.php';
require_once __DIR__ . '/lib/RenovatioLongJob.php';

ModuleManager::registerMenuGroup('renovatio.menu.group', 1265, '/renovatio', '🦷');

LongJob::register(RenovatioLongJob::TYPE_IMPORT, [
    'module' => 'renovatio',
    'permission' => 'renovatio.import',
    'defaults' => ['tick_seconds' => 45],
    'contexts' => [
        'ui' => ['tick_seconds' => 45],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [RenovatioLongJob::class, 'onStart'],
    'tick' => [RenovatioLongJob::class, 'tick'],
]);

$pages = [
    '/renovatio' => ['permission' => 'renovatio.view', 'methods' => ['GET', 'POST'], 'file' => 'status.php'],
    '/renovatio/import' => ['permission' => 'renovatio.import', 'methods' => ['GET', 'POST'], 'file' => 'import.php'],
    '/renovatio/import/longjob' => ['permission' => 'renovatio.import', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/renovatio/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/renovatio/jobs/ping' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_ping.php'],
    '/renovatio/jobs/import-refs' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_refs.php'],
    '/renovatio/jobs/import-clients' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clients.php'],
    '/renovatio/jobs/import-schedule' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_schedule.php'],
    '/renovatio/jobs/import-workweeks' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_workweeks.php'],
    '/renovatio/jobs/import-payments' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_payments.php'],
    '/renovatio/jobs/outbox' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_outbox.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'renovatio',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/renovatio/pages/' . $file);
        },
    ];
    if (!empty($def['public'])) {
        $route['public'] = true;
    }
    if (array_key_exists('csrf', $def)) {
        $route['csrf'] = $def['csrf'];
    }
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    if (!empty($def['permission'])) {
        $route['permission'] = $def['permission'];
    }
    ModuleManager::registerRoute($path, $route);
}

foreach (['clients.created', 'clients.updated'] as $ev) {
    EventBus::on($ev, static function ($payload) {
        return RenovatioOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return RenovatioOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return RenovatioOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return RenovatioOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

$skipPull = static function (): ?array {
    if (!RenovatioConfig::pullEnabled()) {
        return ['ok' => true, 'skipped' => 1, 'message' => 'pull disabled'];
    }
    return null;
};

Cron::register('renovatio.import_refs', [
    'module' => 'renovatio',
    'label' => 'renovatio.cron.import_refs',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = RenovatioRefsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['services'] ?? 0) + (int)($report['employees_linked'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('renovatio.import_clients', [
    'module' => 'renovatio',
    'label' => 'renovatio.cron.import_clients',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = RenovatioClientsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('renovatio.import_schedule', [
    'module' => 'renovatio',
    'label' => 'renovatio.cron.import_schedule',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('calendar')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'calendar disabled'];
        }
        $report = RenovatioScheduleImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('renovatio.import_workweeks', [
    'module' => 'renovatio',
    'label' => 'renovatio.cron.import_workweeks',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('workweeks')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'workweeks disabled'];
        }
        $report = RenovatioWorkweeksImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['assigned'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('renovatio.import_payments', [
    'module' => 'renovatio',
    'label' => 'renovatio.cron.import_payments',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = RenovatioPaymentsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('renovatio.outbox', [
    'module' => 'renovatio',
    'label' => 'renovatio.cron.outbox',
    'every' => 5,
    'handler' => static function (): array {
        $r = RenovatioOutboxPusher::flush(25);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['processed'] ?? 0),
            'message' => (string)($r['message'] ?? ('errors=' . (int)($r['errors'] ?? 0))),
        ];
    },
]);

Health::register('renovatio.worker_token', 'renovatio', static function (): array {
    if (RenovatioConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'degraded',
        'message' => 'renovatio.worker_token missing or CHANGE_ME — jobs will reject',
        'meta' => ['hint' => '/renovatio/settings'],
    ];
}, 'Renovatio job worker token');

Health::register('renovatio.api', 'renovatio', static function (): array {
    if (!RenovatioConfig::pullEnabled() && !RenovatioConfig::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'pull/push disabled'];
    }
    if (RenovatioConfig::apiReady()) {
        return ['status' => 'ok', 'message' => RenovatioConfig::isStub() ? 'stub transport' : 'api_key present'];
    }
    return [
        'status' => 'degraded',
        'message' => 'live transport needs api_key',
        'meta' => ['hint' => '/renovatio/settings'],
    ];
}, 'Renovatio API config');
