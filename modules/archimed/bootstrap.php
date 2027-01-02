<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ArchimedJwt.php';
require_once __DIR__ . '/lib/ArchimedConfig.php';
require_once __DIR__ . '/lib/ArchimedJobsAuth.php';
require_once __DIR__ . '/lib/ArchimedSyncContext.php';
require_once __DIR__ . '/lib/ArchimedIdMapRepository.php';
require_once __DIR__ . '/lib/ArchimedSyncStateRepository.php';
require_once __DIR__ . '/lib/ArchimedOutboxRepository.php';
require_once __DIR__ . '/lib/ArchimedFields.php';
require_once __DIR__ . '/lib/ArchimedMockTransport.php';
require_once __DIR__ . '/lib/ArchimedLiveTransport.php';
require_once __DIR__ . '/lib/ArchimedApiClient.php';
require_once __DIR__ . '/lib/ArchimedImportHub.php';
require_once __DIR__ . '/lib/ArchimedRecordsWriter.php';
require_once __DIR__ . '/lib/ArchimedRefsImporter.php';
require_once __DIR__ . '/lib/ArchimedClientsImporter.php';
require_once __DIR__ . '/lib/ArchimedScheduleImporter.php';
require_once __DIR__ . '/lib/ArchimedWorkweeksImporter.php';
require_once __DIR__ . '/lib/ArchimedPaymentsImporter.php';
require_once __DIR__ . '/lib/ArchimedClinicalImporter.php';
require_once __DIR__ . '/lib/ArchimedOutboxPusher.php';
require_once __DIR__ . '/lib/ArchimedOutboxListener.php';
require_once __DIR__ . '/lib/ArchimedLongJob.php';

ModuleManager::registerMenuGroup('archimed.menu.group', 1261, '/archimed', '🏥');

LongJob::register(ArchimedLongJob::TYPE_IMPORT, [
    'module' => 'archimed',
    'permission' => 'archimed.import',
    'defaults' => ['tick_seconds' => 45],
    'contexts' => [
        'ui' => ['tick_seconds' => 45],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [ArchimedLongJob::class, 'onStart'],
    'tick' => [ArchimedLongJob::class, 'tick'],
]);

$pages = [
    '/archimed' => ['permission' => 'archimed.view', 'methods' => ['GET', 'POST'], 'file' => 'status.php'],
    '/archimed/import' => ['permission' => 'archimed.import', 'methods' => ['GET', 'POST'], 'file' => 'import.php'],
    '/archimed/import/longjob' => ['permission' => 'archimed.import', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/archimed/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/archimed/jobs/ping' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_ping.php'],
    '/archimed/jobs/import-refs' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_refs.php'],
    '/archimed/jobs/import-clients' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clients.php'],
    '/archimed/jobs/import-schedule' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_schedule.php'],
    '/archimed/jobs/import-workweeks' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_workweeks.php'],
    '/archimed/jobs/import-payments' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_payments.php'],
    '/archimed/jobs/import-clinical' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clinical.php'],
    '/archimed/jobs/outbox' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_outbox.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'archimed',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/archimed/pages/' . $file);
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
        return ArchimedOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return ArchimedOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return ArchimedOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return ArchimedOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

$skipPull = static function (): ?array {
    if (!ArchimedConfig::pullEnabled()) {
        return ['ok' => true, 'skipped' => 1, 'message' => 'pull disabled'];
    }
    return null;
};

Cron::register('archimed.import_refs', [
    'module' => 'archimed',
    'label' => 'archimed.cron.import_refs',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = ArchimedRefsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['buildings'] ?? 0) + (int)($report['services'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('archimed.import_clients', [
    'module' => 'archimed',
    'label' => 'archimed.cron.import_clients',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = ArchimedClientsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('archimed.import_schedule', [
    'module' => 'archimed',
    'label' => 'archimed.cron.import_schedule',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('calendar')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'calendar disabled'];
        }
        $report = ArchimedScheduleImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('archimed.import_workweeks', [
    'module' => 'archimed',
    'label' => 'archimed.cron.import_workweeks',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('workweeks')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'workweeks disabled'];
        }
        $report = ArchimedWorkweeksImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['assigned'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('archimed.import_payments', [
    'module' => 'archimed',
    'label' => 'archimed.cron.import_payments',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = ArchimedPaymentsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('archimed.import_clinical', [
    'module' => 'archimed',
    'label' => 'archimed.cron.import_clinical',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ArchimedConfig::keepClinical()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'data_scope is not clinical'];
        }
        $report = ArchimedClinicalImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['written'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('archimed.outbox', [
    'module' => 'archimed',
    'label' => 'archimed.cron.outbox',
    'every' => 5,
    'handler' => static function (): array {
        $r = ArchimedOutboxPusher::flush(25);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['processed'] ?? 0),
            'message' => (string)($r['message'] ?? ('errors=' . (int)($r['errors'] ?? 0))),
        ];
    },
]);

Health::register('archimed.worker_token', 'archimed', static function (): array {
    if (ArchimedConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'degraded',
        'message' => 'archimed.worker_token missing or CHANGE_ME — jobs will reject',
        'meta' => ['hint' => '/archimed/settings'],
    ];
}, 'ArchiMed+ job worker token');

Health::register('archimed.api', 'archimed', static function (): array {
    if (!ArchimedConfig::pullEnabled() && !ArchimedConfig::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'pull/push disabled'];
    }
    if (ArchimedConfig::apiReady()) {
        return ['status' => 'ok', 'message' => ArchimedConfig::isStub() ? 'stub transport' : 'api_id and api_secret present'];
    }
    return [
        'status' => 'degraded',
        'message' => 'live transport needs api_id and api_secret',
        'meta' => ['hint' => '/archimed/settings'],
    ];
}, 'ArchiMed+ API config');
