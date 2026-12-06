<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ImportIdMapRepository.php';
require_once __DIR__ . '/lib/ImportBatchesRepository.php';
require_once __DIR__ . '/lib/ImportMappingCacheRepository.php';
require_once __DIR__ . '/lib/ImportPhone.php';
require_once __DIR__ . '/lib/ImportApply.php';
require_once __DIR__ . '/lib/ImportTabular.php';
require_once __DIR__ . '/lib/ImportLongJob.php';
require_once __DIR__ . '/lib/ImportAgentOps.php';

ImportAgentOps::register();

LongJob::register(ImportLongJob::TYPE_TABULAR, [
    'module' => 'import',
    'permission' => 'import.manage',
    'defaults' => ['tick_seconds' => 60],
    'contexts' => [
        'ui' => ['tick_seconds' => 60],
        'cli' => ['tick_seconds' => 120],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [ImportLongJob::class, 'tabularOnStart'],
    'tick' => [ImportLongJob::class, 'tabularTick'],
]);

LongJob::register(ImportLongJob::TYPE_ROLLBACK, [
    'module' => 'import',
    'permission' => 'import.manage',
    'defaults' => ['tick_seconds' => 60],
    'contexts' => [
        'ui' => ['tick_seconds' => 60],
        'cli' => ['tick_seconds' => 120],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [ImportLongJob::class, 'rollbackOnStart'],
    'tick' => [ImportLongJob::class, 'rollbackTick'],
]);

$pages = [
    '/import' => ['permission' => 'import.view', 'methods' => ['GET'], 'file' => 'list.php'],
    '/import/batches/{id}' => ['permission' => 'import.view', 'methods' => ['GET', 'POST'], 'file' => 'batch.php'],
    '/import/tabular' => ['permission' => 'import.manage', 'methods' => ['GET', 'POST'], 'file' => 'tabular.php'],
    '/import/jobs/tabular' => [
        'permission' => 'import.manage',
        'methods' => ['POST'],
        'file' => 'jobs_tabular.php',
        'csrf' => false,
    ],
    '/import/jobs/rollback' => [
        'permission' => 'import.manage',
        'methods' => ['POST'],
        'file' => 'jobs_rollback.php',
        'csrf' => false,
    ],
];

foreach ($pages as $path => $cfg) {
    $file = (string)$cfg['file'];
    unset($cfg['file']);
    ModuleManager::registerRoute($path, array_merge($cfg, [
        'module' => 'import',
        'handler' => static function () use ($file): void {
            require base_path('modules/import/pages/' . $file);
        },
    ]));
}
