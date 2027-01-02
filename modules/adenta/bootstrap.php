<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/AdentaConfig.php';
require_once __DIR__ . '/lib/AdentaJobsAuth.php';
require_once __DIR__ . '/lib/AdentaSyncContext.php';
require_once __DIR__ . '/lib/AdentaIdMapRepository.php';
require_once __DIR__ . '/lib/AdentaSyncStateRepository.php';
require_once __DIR__ . '/lib/AdentaOutboxRepository.php';
require_once __DIR__ . '/lib/AdentaJournalRepository.php';
require_once __DIR__ . '/lib/AdentaFields.php';
require_once __DIR__ . '/lib/AdentaMockTransport.php';
require_once __DIR__ . '/lib/AdentaApiClient.php';
require_once __DIR__ . '/lib/AdentaInbound.php';
require_once __DIR__ . '/lib/AdentaImportHub.php';
require_once __DIR__ . '/lib/AdentaRefsImporter.php';
require_once __DIR__ . '/lib/AdentaClientsImporter.php';
require_once __DIR__ . '/lib/AdentaScheduleImporter.php';
require_once __DIR__ . '/lib/AdentaWorkweeksImporter.php';
require_once __DIR__ . '/lib/AdentaPaymentsImporter.php';
require_once __DIR__ . '/lib/AdentaOutboxPusher.php';
require_once __DIR__ . '/lib/AdentaOutboxListener.php';
require_once __DIR__ . '/lib/AdentaLongJob.php';

ModuleManager::registerMenuGroup('adenta.menu.group', 1269, '/adenta', '🦷');

LongJob::register(AdentaLongJob::TYPE_IMPORT, [
    'module' => 'adenta',
    'permission' => 'adenta.import',
    'defaults' => ['tick_seconds' => 45],
    'contexts' => [
        'ui' => ['tick_seconds' => 45],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [AdentaLongJob::class, 'onStart'],
    'tick' => [AdentaLongJob::class, 'tick'],
]);

$pages = [
    '/adenta' => ['permission' => 'adenta.view', 'methods' => ['GET', 'POST'], 'file' => 'status.php'],
    '/adenta/import' => ['permission' => 'adenta.import', 'methods' => ['GET', 'POST'], 'file' => 'import.php'],
    '/adenta/import/longjob' => ['permission' => 'adenta.import', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/adenta/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/adenta/jobs/ping' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_ping.php'],
    '/adenta/jobs/import-refs' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_refs.php'],
    '/adenta/jobs/import-clients' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_clients.php'],
    '/adenta/jobs/import-schedule' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_schedule.php'],
    '/adenta/jobs/import-workweeks' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_workweeks.php'],
    '/adenta/jobs/import-payments' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_import_payments.php'],
    '/adenta/jobs/outbox' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_outbox.php'],
    '/adenta/hook' => ['public' => true, 'csrf' => false, 'methods' => ['GET', 'POST'], 'file' => 'inbound_hook.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'adenta',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/adenta/pages/' . $file);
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
        return AdentaOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return AdentaOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return AdentaOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return AdentaOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

$skipPull = static function (): ?array {
    if (!AdentaConfig::pullEnabled()) {
        return ['ok' => true, 'skipped' => 1, 'message' => 'pull disabled'];
    }
    return null;
};

Cron::register('adenta.import_refs', [
    'module' => 'adenta',
    'label' => 'adenta.cron.import_refs',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = AdentaRefsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['services'] ?? 0) + (int)($report['employees_linked'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('adenta.import_clients', [
    'module' => 'adenta',
    'label' => 'adenta.cron.import_clients',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = AdentaClientsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('adenta.import_schedule', [
    'module' => 'adenta',
    'label' => 'adenta.cron.import_schedule',
    'every' => 15,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('calendar')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'calendar disabled'];
        }
        $report = AdentaScheduleImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0) + (int)($report['updated'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('adenta.import_workweeks', [
    'module' => 'adenta',
    'label' => 'adenta.cron.import_workweeks',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        if (!ModuleManager::isEnabled('workweeks')) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'workweeks disabled'];
        }
        $report = AdentaWorkweeksImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['assigned'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? ''),
        ];
    },
]);

Cron::register('adenta.import_payments', [
    'module' => 'adenta',
    'label' => 'adenta.cron.import_payments',
    'every' => 60,
    'handler' => static function () use ($skipPull): array {
        $skip = $skipPull();
        if ($skip !== null) {
            return $skip;
        }
        $report = AdentaPaymentsImporter::run(false);
        return [
            'ok' => !empty($report['ok']),
            'processed' => (int)($report['created'] ?? 0),
            'skipped' => (int)($report['skipped'] ?? 0),
            'message' => (string)($report['error'] ?? $report['message'] ?? ''),
        ];
    },
]);

Cron::register('adenta.outbox', [
    'module' => 'adenta',
    'label' => 'adenta.cron.outbox',
    'every' => 5,
    'handler' => static function (): array {
        $r = AdentaOutboxPusher::flush(25);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['processed'] ?? 0),
            'message' => (string)($r['message'] ?? ('errors=' . (int)($r['errors'] ?? 0))),
        ];
    },
]);

Health::register('adenta.worker_token', 'adenta', static function (): array {
    if (AdentaConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'degraded',
        'message' => 'adenta.worker_token missing or CHANGE_ME — jobs will reject',
        'meta' => ['hint' => '/adenta/settings'],
    ];
}, 'Adenta job worker token');

Health::register('adenta.api', 'adenta', static function (): array {
    if (!AdentaConfig::pullEnabled() && !AdentaConfig::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'pull/push disabled'];
    }
    if (AdentaConfig::apiReady()) {
        return ['status' => 'ok', 'message' => AdentaConfig::isStub() ? 'stub transport' : 'integration key present'];
    }
    return [
        'status' => 'degraded',
        'message' => 'live transport needs hook token',
        'meta' => ['hint' => '/adenta/settings'],
    ];
}, 'Adenta web-script hook');
