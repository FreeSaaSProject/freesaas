<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/IdentConfig.php';
require_once __DIR__ . '/lib/IdentJobsAuth.php';
require_once __DIR__ . '/lib/IdentSyncContext.php';
require_once __DIR__ . '/lib/IdentIdMapRepository.php';
require_once __DIR__ . '/lib/IdentSyncStateRepository.php';
require_once __DIR__ . '/lib/IdentOutboxRepository.php';
require_once __DIR__ . '/lib/IdentTimetableRepository.php';
require_once __DIR__ . '/lib/IdentFields.php';
require_once __DIR__ . '/lib/IdentMockTransport.php';
require_once __DIR__ . '/lib/IdentApiClient.php';
require_once __DIR__ . '/lib/IdentInbound.php';
require_once __DIR__ . '/lib/IdentTickets.php';
require_once __DIR__ . '/lib/IdentImportHub.php';
require_once __DIR__ . '/lib/IdentRefsImporter.php';
require_once __DIR__ . '/lib/IdentClientsImporter.php';
require_once __DIR__ . '/lib/IdentScheduleImporter.php';
require_once __DIR__ . '/lib/IdentWorkweeksImporter.php';
require_once __DIR__ . '/lib/IdentPaymentsImporter.php';
require_once __DIR__ . '/lib/IdentOutboxPusher.php';
require_once __DIR__ . '/lib/IdentOutboxListener.php';
require_once __DIR__ . '/lib/IdentLongJob.php';

ModuleManager::registerMenuGroup('ident.menu.group', 1267, '/ident', '🦷');

LongJob::register(IdentLongJob::TYPE_IMPORT, [
    'module' => 'ident',
    'permission' => 'ident.import',
    'defaults' => ['tick_seconds' => 45],
    'contexts' => [
        'ui' => ['tick_seconds' => 45],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [IdentLongJob::class, 'onStart'],
    'tick' => [IdentLongJob::class, 'tick'],
]);

$pages = [
    '/ident' => ['permission' => 'ident.view', 'methods' => ['GET', 'POST'], 'file' => 'status.php'],
    '/ident/import' => ['permission' => 'ident.import', 'methods' => ['GET', 'POST'], 'file' => 'import.php'],
    '/ident/import/longjob' => ['permission' => 'ident.import', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/ident/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/ident/jobs/ping' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_ping.php'],
    '/ident/jobs/import-refs' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_refs.php'],
    '/ident/jobs/import-clients' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clients.php'],
    '/ident/jobs/import-schedule' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_schedule.php'],
    '/ident/jobs/import-workweeks' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_workweeks.php'],
    '/ident/jobs/import-payments' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_payments.php'],
    '/ident/jobs/outbox' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_outbox.php'],
    '/ident/GetTickets' => ['public' => true, 'csrf' => false, 'methods' => ['GET'], 'file' => 'inbound_tickets.php'],
    '/ident/GetFinishedCalls' => ['public' => true, 'csrf' => false, 'methods' => ['GET'], 'file' => 'inbound_finished_calls.php'],
    '/ident/GetOngoingCalls' => ['public' => true, 'csrf' => false, 'methods' => ['GET'], 'file' => 'inbound_ongoing_calls.php'],
    '/ident/PostTimeTable' => ['public' => true, 'csrf' => false, 'methods' => ['POST'], 'file' => 'inbound_timetable.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'ident',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/ident/pages/' . $file);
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
        return IdentOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return IdentOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return IdentOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return IdentOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

$skipPull = static function (): ?array {
    if (!IdentConfig::pullEnabled()) {
        return ['ok' => true, 'skipped' => 1, 'message' => 'pull disabled'];
    }
    return null;
};

Cron::register('ident.import_refs', [
    'module' => 'ident',
    'label' => 'ident.cron.import_refs',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = IdentRefsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['services'] ?? 0) + (int)($report['employees_linked'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('ident.import_clients', [
    'module' => 'ident',
    'label' => 'ident.cron.import_clients',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = IdentClientsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('ident.import_schedule', [
    'module' => 'ident',
    'label' => 'ident.cron.import_schedule',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('calendar')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'calendar disabled'];
        }
        $report = IdentScheduleImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('ident.import_workweeks', [
    'module' => 'ident',
    'label' => 'ident.cron.import_workweeks',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('workweeks')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'workweeks disabled'];
        }
        $report = IdentWorkweeksImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['assigned'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('ident.import_payments', [
    'module' => 'ident',
    'label' => 'ident.cron.import_payments',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = IdentPaymentsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('ident.outbox', [
    'module' => 'ident',
    'label' => 'ident.cron.outbox',
    'every' => 5,
    'handler' => static function (): array {
        $r = IdentOutboxPusher::flush(25);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['processed'] ?? 0),
            'message' => (string)($r['message'] ?? ('errors=' . (int)($r['errors'] ?? 0))),
        ];
    },
]);

Health::register('ident.worker_token', 'ident', static function (): array {
    if (IdentConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'degraded',
        'message' => 'ident.worker_token missing or CHANGE_ME — jobs will reject',
        'meta' => ['hint' => '/ident/settings'],
    ];
}, 'Ident job worker token');

Health::register('ident.api', 'ident', static function (): array {
    if (!IdentConfig::pullEnabled() && !IdentConfig::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'pull/push disabled'];
    }
    if (IdentConfig::apiReady()) {
        return ['status' => 'ok', 'message' => IdentConfig::isStub() ? 'stub transport' : 'integration key present'];
    }
    return [
        'status' => 'degraded',
        'message' => 'live transport needs integration_key',
        'meta' => ['hint' => '/ident/settings'],
    ];
}, 'IDENT HTTP service config');
