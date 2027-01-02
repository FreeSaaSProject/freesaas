#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Fixture smoke for import hub POS ingest + idempotent re-apply + rollback.
 * Skips when import (or clients) is not enabled.
 *
 * Exit: 0 ok/skip, 1 fail
 */
if (!is_dir(dirname(__DIR__) . '/modules/import')) {
    echo "SKIP modules/import is not on disk\n";
    exit(0);
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

if (!ModuleManager::isEnabled('import')) {
    echo "SKIP module import not enabled\n";
    echo "OK\n";
    exit(0);
}
if (!ModuleManager::isEnabled('clients')) {
    echo "SKIP module clients not enabled\n";
    echo "OK\n";
    exit(0);
}

require_once base_path('modules/import/lib/ImportIdMapRepository.php');
require_once base_path('modules/import/lib/ImportBatchesRepository.php');
require_once base_path('modules/import/lib/ImportPhone.php');
require_once base_path('modules/import/lib/ImportApply.php');

if (!ImportIdMapRepository::tableReady() || !ImportBatchesRepository::tableReady()) {
    echo "SKIP import tables missing — run migrate\n";
    echo "OK\n";
    exit(0);
}

$batchExt = 'smoke-pos-' . bin2hex(random_bytes(4));
$phone = '7900' . str_pad((string)random_int(1000000, 9999999), 7, '0', STR_PAD_LEFT);
$clientExt = 'smoke-c-' . substr($batchExt, -6);

$payload = [
    'schema_version' => '1',
    'source' => 'pos',
    'tenant' => 'smoke',
    'external_batch_id' => $batchExt,
    'dry_run' => false,
    'clients' => [[
        'external_id' => $clientExt,
        'name' => 'POS Smoke ' . $clientExt,
        'phone' => $phone,
        'notes' => 'check-import-pos fixture',
    ]],
];

$first = ImportApply::apply($payload);
$assert(!empty($first['ok']), 'first apply ok');
$assert((int)($first['created'] ?? 0) >= 1, 'first apply created>=1 got ' . (int)($first['created'] ?? 0));
$batchId = (int)($first['batch_id'] ?? 0);
$assert($batchId > 0, 'batch_id assigned');

$second = ImportApply::apply($payload);
$assert(!empty($second['ok']), 'idempotent re-apply ok');
$assert(!empty($second['idempotent']) || (int)($second['batch_id'] ?? 0) === $batchId, 'idempotent same batch');
$assert((int)($second['created'] ?? 0) === (int)($first['created'] ?? 0), 'idempotent does not create again');

$local = ImportIdMapRepository::findLocalId('pos', 'smoke', 'client', $clientExt);
$assert($local !== null && $local > 0, 'id map has client');

$rb = ImportApply::rollback($batchId);
$assert(!empty($rb['ok']), 'rollback ok');
$assert((string)(ImportBatchesRepository::find($batchId)['STATUS'] ?? '') === 'rolled_back', 'status rolled_back');

if ($failed > 0) {
    echo "FAIL {$failed}\n";
    exit(1);
}
echo "OK\n";
exit(0);
