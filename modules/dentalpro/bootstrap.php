<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DentalproConfig.php';
require_once __DIR__ . '/lib/DentalproJobsAuth.php';
require_once __DIR__ . '/lib/DentalproSyncContext.php';
require_once __DIR__ . '/lib/DentalproIdMapRepository.php';
require_once __DIR__ . '/lib/DentalproSyncStateRepository.php';
require_once __DIR__ . '/lib/DentalproOutboxRepository.php';
require_once __DIR__ . '/lib/DentalproFields.php';
require_once __DIR__ . '/lib/DentalproMockTransport.php';
require_once __DIR__ . '/lib/DentalproLiveTransport.php';
require_once __DIR__ . '/lib/DentalproApiClient.php';
require_once __DIR__ . '/lib/DentalproImportHub.php';
require_once __DIR__ . '/lib/DentalproRefsImporter.php';
require_once __DIR__ . '/lib/DentalproClientsImporter.php';
require_once __DIR__ . '/lib/DentalproScheduleImporter.php';
require_once __DIR__ . '/lib/DentalproWorkweeksImporter.php';
require_once __DIR__ . '/lib/DentalproPaymentsImporter.php';
require_once __DIR__ . '/lib/DentalproOutboxPusher.php';
require_once __DIR__ . '/lib/DentalproOutboxListener.php';
require_once __DIR__ . '/lib/DentalproLongJob.php';

ModuleManager::registerMenuGroup('dentalpro.menu.group', 1266, '/dentalpro', '🦷');

LongJob::register(DentalproLongJob::TYPE_IMPORT, [
    'module' => 'dentalpro',
    'permission' => 'dentalpro.import',
    'defaults' => ['tick_seconds' => 45],
    'contexts' => [
        'ui' => ['tick_seconds' => 45],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [DentalproLongJob::class, 'onStart'],
    'tick' => [DentalproLongJob::class, 'tick'],
]);

$pages = [
    '/dentalpro' => ['permission' => 'dentalpro.view', 'methods' => ['GET', 'POST'], 'file' => 'status.php'],
    '/dentalpro/import' => ['permission' => 'dentalpro.import', 'methods' => ['GET', 'POST'], 'file' => 'import.php'],
    '/dentalpro/import/longjob' => ['permission' => 'dentalpro.import', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/dentalpro/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/dentalpro/jobs/ping' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_ping.php'],
    '/dentalpro/jobs/import-refs' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_refs.php'],
    '/dentalpro/jobs/import-clients' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clients.php'],
    '/dentalpro/jobs/import-schedule' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_schedule.php'],
    '/dentalpro/jobs/import-workweeks' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_workweeks.php'],
    '/dentalpro/jobs/import-payments' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_payments.php'],
    '/dentalpro/jobs/outbox' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_outbox.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'dentalpro',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/dentalpro/pages/' . $file);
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
        return DentalproOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return DentalproOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return DentalproOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return DentalproOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

$skipPull = static function (): ?array {
    if (!DentalproConfig::pullEnabled()) {
        return ['ok' => true, 'skipped' => 1, 'message' => 'pull disabled'];
    }
    return null;
};

Cron::register('dentalpro.import_refs', [
    'module' => 'dentalpro',
    'label' => 'dentalpro.cron.import_refs',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = DentalproRefsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['services'] ?? 0) + (int)($report['employees_linked'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('dentalpro.import_clients', [
    'module' => 'dentalpro',
    'label' => 'dentalpro.cron.import_clients',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = DentalproClientsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('dentalpro.import_schedule', [
    'module' => 'dentalpro',
    'label' => 'dentalpro.cron.import_schedule',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('calendar')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'calendar disabled'];
        }
        $report = DentalproScheduleImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('dentalpro.import_workweeks', [
    'module' => 'dentalpro',
    'label' => 'dentalpro.cron.import_workweeks',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('workweeks')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'workweeks disabled'];
        }
        $report = DentalproWorkweeksImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['assigned'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('dentalpro.import_payments', [
    'module' => 'dentalpro',
    'label' => 'dentalpro.cron.import_payments',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = DentalproPaymentsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('dentalpro.outbox', [
    'module' => 'dentalpro',
    'label' => 'dentalpro.cron.outbox',
    'every' => 5,
    'handler' => static function (): array {
        $r = DentalproOutboxPusher::flush(25);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['processed'] ?? 0),
            'message' => (string)($r['message'] ?? ('errors=' . (int)($r['errors'] ?? 0))),
        ];
    },
]);

Health::register('dentalpro.worker_token', 'dentalpro', static function (): array {
    if (DentalproConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'degraded',
        'message' => 'dentalpro.worker_token missing or CHANGE_ME — jobs will reject',
        'meta' => ['hint' => '/dentalpro/settings'],
    ];
}, 'Dentalpro job worker token');

Health::register('dentalpro.api', 'dentalpro', static function (): array {
    if (!DentalproConfig::pullEnabled() && !DentalproConfig::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'pull/push disabled'];
    }
    if (DentalproConfig::apiReady()) {
        return ['status' => 'ok', 'message' => DentalproConfig::isStub() ? 'stub transport' : 'api token present'];
    }
    return [
        'status' => 'degraded',
        'message' => 'live transport needs api_base_url, api_token and api_secret',
        'meta' => ['hint' => '/dentalpro/settings'],
    ];
}, 'DentalPRO API config');
