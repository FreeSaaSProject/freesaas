<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/SqnsConfig.php';
require_once __DIR__ . '/lib/SqnsJobsAuth.php';
require_once __DIR__ . '/lib/SqnsSyncContext.php';
require_once __DIR__ . '/lib/SqnsIdMapRepository.php';
require_once __DIR__ . '/lib/SqnsSyncStateRepository.php';
require_once __DIR__ . '/lib/SqnsOutboxRepository.php';
require_once __DIR__ . '/lib/SqnsWebhookEventsRepository.php';
require_once __DIR__ . '/lib/SqnsFields.php';
require_once __DIR__ . '/lib/SqnsMockTransport.php';
require_once __DIR__ . '/lib/SqnsLiveTransport.php';
require_once __DIR__ . '/lib/SqnsApiClient.php';
require_once __DIR__ . '/lib/SqnsImportHub.php';
require_once __DIR__ . '/lib/SqnsRefsImporter.php';
require_once __DIR__ . '/lib/SqnsClientsImporter.php';
require_once __DIR__ . '/lib/SqnsScheduleImporter.php';
require_once __DIR__ . '/lib/SqnsWorkweeksImporter.php';
require_once __DIR__ . '/lib/SqnsPaymentsImporter.php';
require_once __DIR__ . '/lib/SqnsOutboxPusher.php';
require_once __DIR__ . '/lib/SqnsOutboxListener.php';
require_once __DIR__ . '/lib/SqnsWebhookIngest.php';
require_once __DIR__ . '/lib/SqnsHooks.php';
require_once __DIR__ . '/lib/SqnsLongJob.php';

ModuleManager::registerMenuGroup('sqns.menu.group', 1262, '/sqns', '🦷');

LongJob::register(SqnsLongJob::TYPE_IMPORT, [
    'module' => 'sqns',
    'permission' => 'sqns.import',
    'defaults' => ['tick_seconds' => 45],
    'contexts' => [
        'ui' => ['tick_seconds' => 45],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [SqnsLongJob::class, 'onStart'],
    'tick' => [SqnsLongJob::class, 'tick'],
]);

$pages = [
    '/sqns' => ['permission' => 'sqns.view', 'methods' => ['GET', 'POST'], 'file' => 'status.php'],
    '/sqns/import' => ['permission' => 'sqns.import', 'methods' => ['GET', 'POST'], 'file' => 'import.php'],
    '/sqns/import/longjob' => ['permission' => 'sqns.import', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/sqns/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/sqns/jobs/ping' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_ping.php'],
    '/sqns/jobs/import-refs' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_refs.php'],
    '/sqns/jobs/import-clients' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clients.php'],
    '/sqns/jobs/import-schedule' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_schedule.php'],
    '/sqns/jobs/import-workweeks' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_workweeks.php'],
    '/sqns/jobs/import-payments' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_payments.php'],
    '/sqns/jobs/outbox' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_outbox.php'],
    '/sqns/webhook' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'webhook.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'sqns',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/sqns/pages/' . $file);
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
        return SqnsOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return SqnsOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return SqnsOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return SqnsOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

$skipPull = static function (): ?array {
    if (!SqnsConfig::pullEnabled()) {
        return ['ok' => true, 'skipped' => 1, 'message' => 'pull disabled'];
    }
    return null;
};

Cron::register('sqns.import_refs', [
    'module' => 'sqns',
    'label' => 'sqns.cron.import_refs',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = SqnsRefsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['services'] ?? 0) + (int)($report['employees_linked'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('sqns.import_clients', [
    'module' => 'sqns',
    'label' => 'sqns.cron.import_clients',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = SqnsClientsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('sqns.import_schedule', [
    'module' => 'sqns',
    'label' => 'sqns.cron.import_schedule',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('calendar')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'calendar disabled'];
        }
        $report = SqnsScheduleImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('sqns.import_workweeks', [
    'module' => 'sqns',
    'label' => 'sqns.cron.import_workweeks',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('workweeks')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'workweeks disabled'];
        }
        $report = SqnsWorkweeksImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['assigned'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('sqns.import_payments', [
    'module' => 'sqns',
    'label' => 'sqns.cron.import_payments',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = SqnsPaymentsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('sqns.outbox', [
    'module' => 'sqns',
    'label' => 'sqns.cron.outbox',
    'every' => 5,
    'handler' => static function (): array {
        $r = SqnsOutboxPusher::flush(25);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['processed'] ?? 0),
            'message' => (string)($r['message'] ?? ('errors=' . (int)($r['errors'] ?? 0))),
        ];
    },
]);

Health::register('sqns.worker_token', 'sqns', static function (): array {
    if (SqnsConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'degraded',
        'message' => 'sqns.worker_token missing or CHANGE_ME — jobs will reject',
        'meta' => ['hint' => '/sqns/settings'],
    ];
}, 'SQNS job worker token');

Health::register('sqns.api', 'sqns', static function (): array {
    if (!SqnsConfig::pullEnabled() && !SqnsConfig::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'pull/push disabled'];
    }
    if (SqnsConfig::apiReady()) {
        return ['status' => 'ok', 'message' => SqnsConfig::isStub() ? 'stub transport' : 'api_email and api_password present'];
    }
    return [
        'status' => 'degraded',
        'message' => 'live transport needs api_email and api_password',
        'meta' => ['hint' => '/sqns/settings'],
    ];
}, 'SQNS API config');
