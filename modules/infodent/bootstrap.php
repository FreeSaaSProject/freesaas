<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/InfodentConfig.php';
require_once __DIR__ . '/lib/InfodentJobsAuth.php';
require_once __DIR__ . '/lib/InfodentSyncContext.php';
require_once __DIR__ . '/lib/InfodentIdMapRepository.php';
require_once __DIR__ . '/lib/InfodentSyncStateRepository.php';
require_once __DIR__ . '/lib/InfodentOutboxRepository.php';
require_once __DIR__ . '/lib/InfodentXml.php';
require_once __DIR__ . '/lib/InfodentMockTransport.php';
require_once __DIR__ . '/lib/InfodentLiveTransport.php';
require_once __DIR__ . '/lib/InfodentApiClient.php';
require_once __DIR__ . '/lib/InfodentImportHub.php';
require_once __DIR__ . '/lib/InfodentRefsImporter.php';
require_once __DIR__ . '/lib/InfodentRecordsWriter.php';
require_once __DIR__ . '/lib/InfodentClientsImporter.php';
require_once __DIR__ . '/lib/InfodentScheduleImporter.php';
require_once __DIR__ . '/lib/InfodentWorkweeksImporter.php';
require_once __DIR__ . '/lib/InfodentPaymentsImporter.php';
require_once __DIR__ . '/lib/InfodentOutboxPusher.php';
require_once __DIR__ . '/lib/InfodentOutboxListener.php';
require_once __DIR__ . '/lib/InfodentLongJob.php';

ModuleManager::registerMenuGroup('infodent.menu.group', 1260, '/infodent', '🦷');

LongJob::register(InfodentLongJob::TYPE_IMPORT, [
    'module' => 'infodent',
    'permission' => 'infodent.import',
    'defaults' => ['tick_seconds' => 45],
    'contexts' => [
        'ui' => ['tick_seconds' => 45],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [InfodentLongJob::class, 'onStart'],
    'tick' => [InfodentLongJob::class, 'tick'],
]);

$pages = [
    '/infodent' => ['permission' => 'infodent.view', 'methods' => ['GET', 'POST'], 'file' => 'status.php'],
    '/infodent/import' => ['permission' => 'infodent.import', 'methods' => ['GET', 'POST'], 'file' => 'import.php'],
    '/infodent/import/longjob' => ['permission' => 'infodent.import', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/infodent/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/infodent/jobs/ping' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_ping.php'],
    '/infodent/jobs/import-refs' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_refs.php'],
    '/infodent/jobs/import-clients' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clients.php'],
    '/infodent/jobs/import-schedule' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_schedule.php'],
    '/infodent/jobs/import-workweeks' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_workweeks.php'],
    '/infodent/jobs/import-payments' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_payments.php'],
    '/infodent/jobs/outbox' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_outbox.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'infodent',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/infodent/pages/' . $file);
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
        return InfodentOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return InfodentOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return InfodentOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return InfodentOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

$skipPull = static function (): ?array {
    if (!InfodentConfig::pullEnabled()) {
        return ['ok' => true, 'skipped' => 1, 'message' => 'pull disabled'];
    }
    return null;
};

Cron::register('infodent.import_refs', [
    'module' => 'infodent',
    'label' => 'infodent.cron.import_refs',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = InfodentRefsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['filials'] ?? 0) + (int)($report['services'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('infodent.import_clients', [
    'module' => 'infodent',
    'label' => 'infodent.cron.import_clients',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = InfodentClientsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('infodent.import_schedule', [
    'module' => 'infodent',
    'label' => 'infodent.cron.import_schedule',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('calendar')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'calendar disabled'];
        }
        $report = InfodentScheduleImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('infodent.import_workweeks', [
    'module' => 'infodent',
    'label' => 'infodent.cron.import_workweeks',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('workweeks')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'workweeks disabled'];
        }
        $report = InfodentWorkweeksImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['assigned'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('infodent.import_payments', [
    'module' => 'infodent',
    'label' => 'infodent.cron.import_payments',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = InfodentPaymentsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('infodent.outbox', [
    'module' => 'infodent',
    'label' => 'infodent.cron.outbox',
    'every' => 5,
    'handler' => static function (): array {
        $r = InfodentOutboxPusher::flush(25);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['processed'] ?? 0),
            'message' => (string)($r['message'] ?? ('errors=' . (int)($r['errors'] ?? 0))),
        ];
    },
]);

Health::register('infodent.worker_token', 'infodent', static function (): array {
    if (InfodentConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'degraded',
        'message' => 'infodent.worker_token missing or CHANGE_ME — jobs will reject',
        'meta' => ['hint' => '/infodent/settings'],
    ];
}, 'Infodent job worker token');

Health::register('infodent.api', 'infodent', static function (): array {
    if (!InfodentConfig::pullEnabled() && !InfodentConfig::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'pull/push disabled'];
    }
    if (InfodentConfig::apiReady()) {
        return ['status' => 'ok', 'message' => InfodentConfig::isStub() ? 'stub transport' : 'clinic host and cert present'];
    }
    return [
        'status' => 'degraded',
        'message' => 'live transport needs clinic_host and readable cert_path',
        'meta' => ['hint' => '/infodent/settings'],
    ];
}, 'Infodent API config');
