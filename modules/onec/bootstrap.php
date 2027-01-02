<?php
declare(strict_types=1);

// The hub sinks into the import hub (id map, batches, pseudonymized data mode): load its libs first.
foreach (['ImportIdMapRepository', 'ImportBatchesRepository', 'ImportPhone', 'ImportDataMode', 'Pseudonymizer', 'ImportMinimizer', 'ImportApply', 'ImportExtensions'] as $importLib) {
    require_once base_path('modules/import/lib/' . $importLib . '.php');
}
require_once __DIR__ . '/lib/OnecLookups.php';
require_once __DIR__ . '/lib/OnecConfiguration.php';
require_once __DIR__ . '/lib/OnecConfigurations.php';
require_once __DIR__ . '/lib/OnecValue.php';
require_once __DIR__ . '/lib/OnecTransport.php';
require_once __DIR__ . '/lib/OnecWriteTransport.php';
require_once __DIR__ . '/lib/OnecWritable.php';
require_once __DIR__ . '/lib/OnecODataTransport.php';
require_once __DIR__ . '/lib/OnecMockTransport.php';
require_once __DIR__ . '/lib/OnecConnectionsRepository.php';
require_once __DIR__ . '/lib/OnecStateRepository.php';
require_once __DIR__ . '/lib/OnecOutboxRepository.php';
require_once __DIR__ . '/lib/OnecSyncContext.php';
require_once __DIR__ . '/lib/OnecProjector.php';
require_once __DIR__ . '/lib/OnecSync.php';
require_once __DIR__ . '/lib/OnecOutboxPusher.php';
require_once __DIR__ . '/lib/OnecOutboxListener.php';
require_once __DIR__ . '/lib/OnecLongJob.php';
require_once __DIR__ . '/lib/OnecHooks.php';

EventBus::on('security.access.collect', [OnecHooks::class, 'onAccessCollect']);
EventBus::on('advisor.collect', [OnecHooks::class, 'onAdvisor']);

foreach (['clients.created', 'clients.updated'] as $ev) {
    EventBus::on($ev, static function ($payload) {
        return OnecOutboxListener::onClientsChanged(is_array($payload) ? $payload : []);
    });
}
EventBus::on('calendar.event.saved', static function ($payload) {
    return OnecOutboxListener::onCalendarEventSaved(is_array($payload) ? $payload : []);
});
EventBus::on('calendar.event.deleted', static function ($payload) {
    return OnecOutboxListener::onCalendarEventDeleted(is_array($payload) ? $payload : []);
});
EventBus::on('booking.book.after', static function ($payload) {
    return OnecOutboxListener::onBookingAfter(is_array($payload) ? $payload : []);
});

LongJob::register(OnecLongJob::TYPE, [
    'module' => 'onec',
    'permission' => 'onec.sync',
    'defaults' => ['tick_seconds' => 40],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [OnecLongJob::class, 'onStart'],
    'tick' => [OnecLongJob::class, 'tick'],
]);

// Single delete on the connection screen (EntityDelete). Director only: the connection holds a credential.
BulkActions::register('onec_connections', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'onec.manage',
    'confirm' => 'onec.delete_confirm',
    'run' => static function (array $ids, array $params): array {
        unset($params);
        if (!Auth::capability('SUPERADMIN_ACCESS')) {
            return ['done' => 0, 'skipped' => $ids];
        }
        foreach ($ids as $id) {
            OnecConnectionsRepository::delete((int)$id);
        }

        return ['done' => count($ids), 'skipped' => []];
    },
]);

$onecPages = [
    '/onec' => ['permission' => 'onec.view', 'methods' => ['GET'], 'file' => 'index.php'],
    '/onec/runs' => ['permission' => 'onec.view', 'methods' => ['GET'], 'file' => 'runs.php'],
    '/onec/connection' => ['permission' => 'onec.manage', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'connection.php'],
    '/onec/longjob' => ['permission' => 'onec.sync', 'methods' => ['POST'], 'file' => 'longjob.php'],
];
foreach ($onecPages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'onec',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/onec/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

// Incremental sync: a few pages per tick; cursors persist, so a big first load simply continues on the next tick.
Cron::register('onec.sync', [
    'module' => 'onec',
    'label' => 'onec.cron.sync',
    'every' => 15,
    'handler' => static function (): array {
        $ran = 0;
        $created = 0;
        $errors = 0;
        foreach (OnecConnectionsRepository::all() as $conn) {
            if (empty($conn['enabled']) || (string)$conn['config_id'] === '') {
                continue;
            }
            if (!empty($conn['pull_enabled'])) {
                $res = OnecSync::run((int)$conn['id'], ['max_pages' => 10, 'by' => 'cron']);
                $ran++;
                $created += $res['created'] + $res['updated'];
                $errors += $res['errors'] + ($res['error'] !== '' && $res['error'] !== 'pull_disabled' ? 1 : 0);
            }
            if (!empty($conn['push_enabled'])) {
                $flush = OnecOutboxPusher::flush((int)$conn['id'], 20);
                $created += $flush['processed'];
                $errors += $flush['errors'];
            }
        }

        return [
            'ok' => $errors === 0,
            'processed' => $created,
            'skipped' => 0,
            'message' => 'connections=' . $ran . ' applied=' . $created . ' errors=' . $errors,
        ];
    },
]);
