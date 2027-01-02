<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DentistPlusConfig.php';
require_once __DIR__ . '/lib/DentistPlusJobsAuth.php';
require_once __DIR__ . '/lib/DentistPlusSyncContext.php';
require_once __DIR__ . '/lib/DentistPlusIdMapRepository.php';
require_once __DIR__ . '/lib/DentistPlusSyncStateRepository.php';
require_once __DIR__ . '/lib/DentistPlusOutboxRepository.php';
require_once __DIR__ . '/lib/DentistPlusFields.php';
require_once __DIR__ . '/lib/DentistPlusMockTransport.php';
require_once __DIR__ . '/lib/DentistPlusLiveTransport.php';
require_once __DIR__ . '/lib/DentistPlusApiClient.php';
require_once __DIR__ . '/lib/DentistPlusImportHub.php';
require_once __DIR__ . '/lib/DentistPlusRefsImporter.php';
require_once __DIR__ . '/lib/DentistPlusClientsImporter.php';
require_once __DIR__ . '/lib/DentistPlusScheduleImporter.php';
require_once __DIR__ . '/lib/DentistPlusWorkweeksImporter.php';
require_once __DIR__ . '/lib/DentistPlusPaymentsImporter.php';
require_once __DIR__ . '/lib/DentistPlusOutboxPusher.php';
require_once __DIR__ . '/lib/DentistPlusOutboxListener.php';
require_once __DIR__ . '/lib/DentistPlusLongJob.php';

ModuleManager::registerMenuGroup('dentistplus.menu.group', 1264, '/dentistplus', '🦷');

LongJob::register(DentistPlusLongJob::TYPE_IMPORT, [
    'module' => 'dentistplus',
    'permission' => 'dentistplus.import',
    'defaults' => ['tick_seconds' => 45],
    'contexts' => [
        'ui' => ['tick_seconds' => 45],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [DentistPlusLongJob::class, 'onStart'],
    'tick' => [DentistPlusLongJob::class, 'tick'],
]);

$pages = [
    '/dentistplus' => ['permission' => 'dentistplus.view', 'methods' => ['GET', 'POST'], 'file' => 'status.php'],
    '/dentistplus/import' => ['permission' => 'dentistplus.import', 'methods' => ['GET', 'POST'], 'file' => 'import.php'],
    '/dentistplus/import/longjob' => ['permission' => 'dentistplus.import', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/dentistplus/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/dentistplus/jobs/ping' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_ping.php'],
    '/dentistplus/jobs/import-refs' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_refs.php'],
    '/dentistplus/jobs/import-clients' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clients.php'],
    '/dentistplus/jobs/import-schedule' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_schedule.php'],
    '/dentistplus/jobs/import-workweeks' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_workweeks.php'],
    '/dentistplus/jobs/import-payments' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_payments.php'],
    '/dentistplus/jobs/outbox' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_outbox.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'dentistplus',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/dentistplus/pages/' . $file);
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
        return DentistPlusOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return DentistPlusOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return DentistPlusOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return DentistPlusOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

$skipPull = static function (): ?array {
    if (!DentistPlusConfig::pullEnabled()) {
        return ['ok' => true, 'skipped' => 1, 'message' => 'pull disabled'];
    }
    return null;
};

Cron::register('dentistplus.import_refs', [
    'module' => 'dentistplus',
    'label' => 'dentistplus.cron.import_refs',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = DentistPlusRefsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['services'] ?? 0) + (int)($report['employees_linked'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('dentistplus.import_clients', [
    'module' => 'dentistplus',
    'label' => 'dentistplus.cron.import_clients',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = DentistPlusClientsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('dentistplus.import_schedule', [
    'module' => 'dentistplus',
    'label' => 'dentistplus.cron.import_schedule',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('calendar')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'calendar disabled'];
        }
        $report = DentistPlusScheduleImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('dentistplus.import_workweeks', [
    'module' => 'dentistplus',
    'label' => 'dentistplus.cron.import_workweeks',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('workweeks')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'workweeks disabled'];
        }
        $report = DentistPlusWorkweeksImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['assigned'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('dentistplus.import_payments', [
    'module' => 'dentistplus',
    'label' => 'dentistplus.cron.import_payments',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = DentistPlusPaymentsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('dentistplus.outbox', [
    'module' => 'dentistplus',
    'label' => 'dentistplus.cron.outbox',
    'every' => 5,
    'handler' => static function (): array {
        $r = DentistPlusOutboxPusher::flush(25);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['processed'] ?? 0),
            'message' => (string)($r['message'] ?? ('errors=' . (int)($r['errors'] ?? 0))),
        ];
    },
]);

Health::register('dentistplus.worker_token', 'dentistplus', static function (): array {
    if (DentistPlusConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'degraded',
        'message' => 'dentistplus.worker_token missing or CHANGE_ME — jobs will reject',
        'meta' => ['hint' => '/dentistplus/settings'],
    ];
}, 'Dentist Plus job worker token');

Health::register('dentistplus.api', 'dentistplus', static function (): array {
    if (!DentistPlusConfig::pullEnabled() && !DentistPlusConfig::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'pull/push disabled'];
    }
    if (DentistPlusConfig::apiReady()) {
        return ['status' => 'ok', 'message' => DentistPlusConfig::isStub() ? 'stub transport' : 'api_login and api_password present'];
    }
    return [
        'status' => 'degraded',
        'message' => 'live transport needs api_login and api_password',
        'meta' => ['hint' => '/dentistplus/settings'],
    ];
}, 'Dentist Plus API config');
