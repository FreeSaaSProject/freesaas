<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DepoTagParser.php';
require_once __DIR__ . '/lib/TinvestApiClient.php';
require_once __DIR__ . '/lib/TinvestAccountsRepository.php';
require_once __DIR__ . '/lib/BrokerSnapshotsRepository.php';
require_once __DIR__ . '/lib/TinvestSyncService.php';
require_once __DIR__ . '/lib/LiquidAssetsReport.php';
require_once __DIR__ . '/lib/LiquidAssetsLongJob.php';
require_once __DIR__ . '/lib/LiquidAssetsLedgerHooks.php';

Assets::register('liquid_assets', [
    'css' => ['liquid_assets.css'],
    'js' => ['liquid_assets.js'],
]);

EventBus::on('bi.datasets', static function ($payload) {
    if (!is_array($payload) || !class_exists('BiDatasetCatalog', false)
        || !Database::tableExists('base_broker_snapshots')
    ) {
        return is_array($payload) ? $payload : ['datasets' => []];
    }
    $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];
    $list[] = BiDatasetCatalog::define(
        'liquid_assets',
        'Broker snapshots',
        'base_broker_snapshots',
        'liquid_assets',
        [
            'period_field' => 'DT',
            'period_kind' => 'inclusive_dt',
            'filters' => [],
            'fields' => [
                ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                ['id' => 'dt', 'col' => 'DT', 'type' => 'datetime'],
                ['id' => 'total_value', 'col' => 'TOTAL_VALUE', 'type' => 'float', 'agg' => true],
                ['id' => 'fund_id', 'col' => 'ID_FUND', 'type' => 'int'],
                ['id' => 'source', 'col' => 'SOURCE', 'type' => 'string'],
            ],
            'joins' => [],
        ]
    );
    $payload['datasets'] = $list;
    return $payload;
});

if (ModuleManager::isEnabled('ledger')) {
    LiquidAssetsLedgerHooks::register();
}

LongJob::register(LiquidAssetsLongJob::TYPE_TINVEST_SYNC, [
    'module' => 'liquid_assets',
    'permission' => 'liquid_assets.edit',
    'defaults' => ['tick_seconds' => 60],
    'contexts' => [
        'ui' => ['tick_seconds' => 60],
        'cli' => ['tick_seconds' => 120],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [LiquidAssetsLongJob::class, 'syncOnStart'],
    'tick' => [LiquidAssetsLongJob::class, 'syncTick'],
]);

$pages = [
    '/liquid-assets' => ['permission' => 'liquid_assets.view', 'methods' => ['GET', 'POST'], 'file' => 'report.php'],
    '/liquid-assets/longjob' => ['permission' => 'liquid_assets.edit', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/liquid-assets/accounts' => ['permission' => 'liquid_assets.view', 'methods' => ['GET', 'POST'], 'file' => 'accounts.php'],
    '/liquid-assets/accounts/new' => ['permission' => 'liquid_assets.edit', 'methods' => ['GET', 'POST'], 'file' => 'account_edit.php'],
    '/liquid-assets/accounts/{id}/edit' => ['permission' => 'liquid_assets.edit', 'methods' => ['GET', 'POST'], 'file' => 'account_edit.php'],
];
foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'liquid_assets',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/liquid_assets/pages/' . $file);
        },
    ]);
}

BulkActions::register('liquid_assets_accounts', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'liquid_assets.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => TinvestAccountsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
