<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/MedodsConfig.php';
require_once __DIR__ . '/lib/MedodsJobsAuth.php';
require_once __DIR__ . '/lib/MedodsSyncContext.php';
require_once __DIR__ . '/lib/MedodsIdMapRepository.php';
require_once __DIR__ . '/lib/MedodsSyncStateRepository.php';
require_once __DIR__ . '/lib/MedodsOutboxRepository.php';
require_once __DIR__ . '/lib/MedodsFields.php';
require_once __DIR__ . '/lib/MedodsJwt.php';
require_once __DIR__ . '/lib/MedodsMockTransport.php';
require_once __DIR__ . '/lib/MedodsLiveTransport.php';
require_once __DIR__ . '/lib/MedodsApiClient.php';
require_once __DIR__ . '/lib/MedodsImportHub.php';
require_once __DIR__ . '/lib/MedodsRefsImporter.php';
require_once __DIR__ . '/lib/MedodsClientsImporter.php';
require_once __DIR__ . '/lib/MedodsScheduleImporter.php';
require_once __DIR__ . '/lib/MedodsWorkweeksImporter.php';
require_once __DIR__ . '/lib/MedodsPaymentsImporter.php';
require_once __DIR__ . '/lib/MedodsRecordsWriter.php';
require_once __DIR__ . '/lib/MedodsClinicalImporter.php';
require_once __DIR__ . '/lib/MedodsOutboxPusher.php';
require_once __DIR__ . '/lib/MedodsOutboxListener.php';
require_once __DIR__ . '/lib/MedodsLongJob.php';

ModuleManager::registerMenuGroup('medods.menu.group', 1263, '/medods', '🦷');

LongJob::register(MedodsLongJob::TYPE_IMPORT, [
    'module' => 'medods',
    'permission' => 'medods.import',
    'defaults' => ['tick_seconds' => 45],
    'contexts' => [
        'ui' => ['tick_seconds' => 45],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [MedodsLongJob::class, 'onStart'],
    'tick' => [MedodsLongJob::class, 'tick'],
]);

$pages = [
    '/medods' => ['permission' => 'medods.view', 'methods' => ['GET', 'POST'], 'file' => 'status.php'],
    '/medods/import' => ['permission' => 'medods.import', 'methods' => ['GET', 'POST'], 'file' => 'import.php'],
    '/medods/import/longjob' => ['permission' => 'medods.import', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/medods/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/medods/jobs/ping' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_ping.php'],
    '/medods/jobs/import-refs' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_refs.php'],
    '/medods/jobs/import-clients' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clients.php'],
    '/medods/jobs/import-schedule' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_schedule.php'],
    '/medods/jobs/import-workweeks' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_workweeks.php'],
    '/medods/jobs/import-payments' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_payments.php'],
    '/medods/jobs/import-clinical' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clinical.php'],
    '/medods/jobs/outbox' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_outbox.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'medods',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/medods/pages/' . $file);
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
        return MedodsOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return MedodsOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return MedodsOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return MedodsOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

$skipPull = static function (): ?array {
    if (!MedodsConfig::pullEnabled()) {
        return ['ok' => true, 'skipped' => 1, 'message' => 'pull disabled'];
    }
    return null;
};

Cron::register('medods.import_refs', [
    'module' => 'medods',
    'label' => 'medods.cron.import_refs',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = MedodsRefsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['services'] ?? 0) + (int)($report['employees_linked'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('medods.import_clients', [
    'module' => 'medods',
    'label' => 'medods.cron.import_clients',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = MedodsClientsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('medods.import_schedule', [
    'module' => 'medods',
    'label' => 'medods.cron.import_schedule',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('calendar')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'calendar disabled'];
        }
        $report = MedodsScheduleImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('medods.import_workweeks', [
    'module' => 'medods',
    'label' => 'medods.cron.import_workweeks',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('workweeks')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'workweeks disabled'];
        }
        $report = MedodsWorkweeksImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['assigned'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('medods.import_payments', [
    'module' => 'medods',
    'label' => 'medods.cron.import_payments',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = MedodsPaymentsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('medods.import_clinical', [
    'module' => 'medods',
    'label' => 'medods.cron.import_clinical',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!MedodsConfig::keepClinical()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'data_scope is not clinical'];
        }
        $report = MedodsClinicalImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['written'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('medods.outbox', [
    'module' => 'medods',
    'label' => 'medods.cron.outbox',
    'every' => 5,
    'handler' => static function (): array {
        $r = MedodsOutboxPusher::flush(25);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['processed'] ?? 0),
            'message' => (string)($r['message'] ?? ('errors=' . (int)($r['errors'] ?? 0))),
        ];
    },
]);

Health::register('medods.worker_token', 'medods', static function (): array {
    if (MedodsConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'degraded',
        'message' => 'medods.worker_token missing or CHANGE_ME — jobs will reject',
        'meta' => ['hint' => '/medods/settings'],
    ];
}, 'MEDODS job worker token');

Health::register('medods.api', 'medods', static function (): array {
    if (!MedodsConfig::pullEnabled() && !MedodsConfig::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'pull/push disabled'];
    }
    if (MedodsConfig::apiReady()) {
        return ['status' => 'ok', 'message' => MedodsConfig::isStub() ? 'stub transport' : 'api_identity and api_secret present'];
    }
    return [
        'status' => 'degraded',
        'message' => 'live transport needs api_identity and api_secret',
        'meta' => ['hint' => '/medods/settings'],
    ];
}, 'MEDODS API config');
