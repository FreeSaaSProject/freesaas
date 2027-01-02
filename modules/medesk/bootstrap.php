<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/MedeskConfig.php';
require_once __DIR__ . '/lib/MedeskJobsAuth.php';
require_once __DIR__ . '/lib/MedeskSyncContext.php';
require_once __DIR__ . '/lib/MedeskIdMapRepository.php';
require_once __DIR__ . '/lib/MedeskSyncStateRepository.php';
require_once __DIR__ . '/lib/MedeskOutboxRepository.php';
require_once __DIR__ . '/lib/MedeskFields.php';
require_once __DIR__ . '/lib/MedeskMockTransport.php';
require_once __DIR__ . '/lib/MedeskLiveTransport.php';
require_once __DIR__ . '/lib/MedeskApiClient.php';
require_once __DIR__ . '/lib/MedeskImportHub.php';
require_once __DIR__ . '/lib/MedeskRefsImporter.php';
require_once __DIR__ . '/lib/MedeskClientsImporter.php';
require_once __DIR__ . '/lib/MedeskScheduleImporter.php';
require_once __DIR__ . '/lib/MedeskWorkweeksImporter.php';
require_once __DIR__ . '/lib/MedeskPaymentsImporter.php';
require_once __DIR__ . '/lib/MedeskOutboxPusher.php';
require_once __DIR__ . '/lib/MedeskOutboxListener.php';
require_once __DIR__ . '/lib/MedeskLongJob.php';

ModuleManager::registerMenuGroup('medesk.menu.group', 1268, '/medesk', '🦷');

LongJob::register(MedeskLongJob::TYPE_IMPORT, [
    'module' => 'medesk',
    'permission' => 'medesk.import',
    'defaults' => ['tick_seconds' => 45],
    'contexts' => [
        'ui' => ['tick_seconds' => 45],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [MedeskLongJob::class, 'onStart'],
    'tick' => [MedeskLongJob::class, 'tick'],
]);

$pages = [
    '/medesk' => ['permission' => 'medesk.view', 'methods' => ['GET', 'POST'], 'file' => 'status.php'],
    '/medesk/import' => ['permission' => 'medesk.import', 'methods' => ['GET', 'POST'], 'file' => 'import.php'],
    '/medesk/import/longjob' => ['permission' => 'medesk.import', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/medesk/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/medesk/jobs/ping' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_ping.php'],
    '/medesk/jobs/import-refs' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_refs.php'],
    '/medesk/jobs/import-clients' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clients.php'],
    '/medesk/jobs/import-schedule' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_schedule.php'],
    '/medesk/jobs/import-workweeks' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_workweeks.php'],
    '/medesk/jobs/import-payments' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_payments.php'],
    '/medesk/jobs/outbox' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_outbox.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'medesk',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/medesk/pages/' . $file);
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
        return MedeskOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return MedeskOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return MedeskOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return MedeskOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

$skipPull = static function (): ?array {
    if (!MedeskConfig::pullEnabled()) {
        return ['ok' => true, 'skipped' => 1, 'message' => 'pull disabled'];
    }
    return null;
};

Cron::register('medesk.import_refs', [
    'module' => 'medesk',
    'label' => 'medesk.cron.import_refs',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = MedeskRefsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['services'] ?? 0) + (int)($report['employees_linked'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('medesk.import_clients', [
    'module' => 'medesk',
    'label' => 'medesk.cron.import_clients',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = MedeskClientsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('medesk.import_schedule', [
    'module' => 'medesk',
    'label' => 'medesk.cron.import_schedule',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('calendar')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'calendar disabled'];
        }
        $report = MedeskScheduleImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('medesk.import_workweeks', [
    'module' => 'medesk',
    'label' => 'medesk.cron.import_workweeks',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('workweeks')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'workweeks disabled'];
        }
        $report = MedeskWorkweeksImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['assigned'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('medesk.import_payments', [
    'module' => 'medesk',
    'label' => 'medesk.cron.import_payments',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = MedeskPaymentsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('medesk.outbox', [
    'module' => 'medesk',
    'label' => 'medesk.cron.outbox',
    'every' => 5,
    'handler' => static function (): array {
        $r = MedeskOutboxPusher::flush(25);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['processed'] ?? 0),
            'message' => (string)($r['message'] ?? ('errors=' . (int)($r['errors'] ?? 0))),
        ];
    },
]);

Health::register('medesk.worker_token', 'medesk', static function (): array {
    if (MedeskConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'degraded',
        'message' => 'medesk.worker_token missing or CHANGE_ME — jobs will reject',
        'meta' => ['hint' => '/medesk/settings'],
    ];
}, 'Medesk job worker token');

Health::register('medesk.api', 'medesk', static function (): array {
    if (!MedeskConfig::pullEnabled() && !MedeskConfig::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'pull/push disabled'];
    }
    if (MedeskConfig::apiReady()) {
        return ['status' => 'ok', 'message' => MedeskConfig::isStub() ? 'stub transport' : 'api token present'];
    }
    return [
        'status' => 'degraded',
        'message' => 'live transport needs api_base_url and api_token',
        'meta' => ['hint' => '/medesk/settings'],
    ];
}, 'Medesk API config');
