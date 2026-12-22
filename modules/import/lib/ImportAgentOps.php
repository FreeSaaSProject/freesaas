<?php
declare(strict_types=1);

/**
 * Surface A (/agent/pos/*) — platform agent_token POS ingest + batch rollback (RM-21).
 */
final class ImportAgentOps
{
    public static function register(): void
    {
        AgentOps::registerModuleOp('POST', '/agent/pos/ingest', 'import.pos.ingest', [self::class, 'ingest'], [
            'description' => 'Ingest MIS/POS JSON batch: clients, staff, services, procedures, cash_moves, refunds. Idempotent by source+external_batch_id when applied.',
            'body' => [
                'schema_version', 'source', 'tenant', 'external_batch_id', 'dry_run',
                'clients', 'staff', 'services', 'procedures', 'cash_moves', 'refunds',
            ],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/pos/rollback', 'import.pos.rollback', [self::class, 'rollback'], [
            'description' => 'Rollback an applied import batch by batch_id (created rows only).',
            'body' => ['batch_id'],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/pos/batch', 'import.pos.batch', [self::class, 'batch'], [
            'description' => 'Get import batch status. Query: id= or source= + external_batch_id=',
            'query' => ['id', 'source', 'external_batch_id'],
        ]);

        AgentOps::registerModuleOp('GET', '/agent/import/mode', 'import.mode.status', [self::class, 'modeStatus'], [
            'description' => 'Import data mode (identified|pseudonymized): key status, real/pseudonymized client counts, blocked client writes, exit plan when pseudonymized.',
        ]);
        AgentOps::registerModuleOp('POST', '/agent/import/mode/enter', 'import.mode.enter', [self::class, 'modeEnter'], [
            'description' => 'Switch to the pseudonymized (analytics-only) data mode. Refused while base_clients holds real clients.',
        ]);
        AgentOps::registerModuleOp('POST', '/agent/import/mode/exit', 'import.mode.exit', [self::class, 'modeExit'], [
            'description' => 'Return to identified mode: purge pseudonymized rows (tables truncated when fully garbage), verify, flip. Blocks until done; body confirm=purge.',
            'body' => ['confirm'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/import/mode/rotate-key', 'import.mode.rotate_key', [self::class, 'modeRotateKey'], [
            'description' => 'Add a new pseudonymization key (old keys stay for lookups; records under different keys are not linked).',
        ]);
        AgentOps::registerModuleOp('POST', '/agent/import/mode/settings', 'import.mode.settings', [self::class, 'modeSettings'], [
            'description' => 'Pseudonymized mode settings: keep_staff_names (0|1), purge_extra_tables (table:column,…).',
            'body' => ['keep_staff_names', 'purge_extra_tables'],
        ]);

        $routes = [
            '/agent/pos/ingest' => ['POST'],
            '/agent/pos/rollback' => ['POST'],
            '/agent/pos/batch' => ['GET'],
            '/agent/import/mode' => ['GET'],
            '/agent/import/mode/enter' => ['POST'],
            '/agent/import/mode/exit' => ['POST'],
            '/agent/import/mode/rotate-key' => ['POST'],
            '/agent/import/mode/settings' => ['POST'],
        ];
        foreach ($routes as $path => $methods) {
            ModuleManager::registerRoute($path, [
                'module' => 'import',
                'public' => true,
                'csrf' => false,
                'methods' => $methods,
                'handler' => static function (): void {
                    require_once base_path('app/agent_http.php');
                },
            ]);
        }
    }

    /** @return array<string,mixed> */
    public static function modeStatus(): array
    {
        return ImportModeOps::status();
    }

    /** @return array<string,mixed> */
    public static function modeEnter(): array
    {
        return ImportModeOps::enter();
    }

    /** @return array<string,mixed> */
    public static function modeExit(): array
    {
        $body = AgentOps::requestInput();
        return ImportModeOps::leave(is_array($body) ? $body : []);
    }

    /** @return array<string,mixed> */
    public static function modeRotateKey(): array
    {
        return ImportModeOps::rotateKey();
    }

    /** @return array<string,mixed> */
    public static function modeSettings(): array
    {
        $body = AgentOps::requestInput();
        return ImportModeOps::saveSettings(is_array($body) ? $body : []);
    }

    /** @return array<string,mixed> */
    public static function ingest(): array
    {
        $body = AgentOps::requestInput();
        if (!is_array($body) || $body === []) {
            return ['ok' => false, 'error' => 'JSON body required', 'http' => 400];
        }
        $source = trim((string)($body['source'] ?? ''));
        if ($source === '') {
            return ['ok' => false, 'error' => 'source required', 'http' => 400];
        }
        $result = ImportApply::apply([
            'schema_version' => (string)($body['schema_version'] ?? '1'),
            'source' => $source,
            'tenant' => trim((string)($body['tenant'] ?? '')),
            'external_batch_id' => trim((string)($body['external_batch_id'] ?? '')),
            'dry_run' => !empty($body['dry_run']),
            'clients' => is_array($body['clients'] ?? null) ? $body['clients'] : [],
            'staff' => is_array($body['staff'] ?? null) ? $body['staff'] : [],
            'services' => is_array($body['services'] ?? null) ? $body['services'] : [],
            'procedures' => is_array($body['procedures'] ?? null) ? $body['procedures'] : [],
            'cash_moves' => is_array($body['cash_moves'] ?? null) ? $body['cash_moves'] : [],
            'refunds' => is_array($body['refunds'] ?? null) ? $body['refunds'] : [],
            'meta' => is_array($body['meta'] ?? null) ? $body['meta'] : [],
            'user_id' => 0,
        ]);
        if (empty($result['ok']) && !empty($result['error'])) {
            $result['http'] = 400;
        }
        return $result;
    }

    /** @return array<string,mixed> */
    public static function rollback(): array
    {
        $body = AgentOps::requestInput();
        $batchId = (int)($body['batch_id'] ?? 0);
        if ($batchId < 1) {
            return ['ok' => false, 'error' => 'batch_id required', 'http' => 400];
        }
        $result = ImportApply::rollback($batchId);
        if (empty($result['ok'])) {
            $result['http'] = 400;
        }
        return $result;
    }

    /** @return array<string,mixed> */
    public static function batch(): array
    {
        $id = (int)($_GET['id'] ?? 0);
        $row = null;
        if ($id > 0) {
            $row = ImportBatchesRepository::find($id);
        } else {
            $source = trim((string)($_GET['source'] ?? ''));
            $ext = trim((string)($_GET['external_batch_id'] ?? ''));
            if ($source !== '' && $ext !== '') {
                $row = ImportBatchesRepository::findByExternal($source, $ext);
            }
        }
        if ($row === null) {
            return ['ok' => false, 'error' => 'batch not found', 'http' => 404];
        }
        $batchId = (int)$row['ID'];
        return [
            'ok' => true,
            'batch' => [
                'id' => $batchId,
                'source' => (string)$row['SOURCE'],
                'tenant' => (string)$row['TENANT'],
                'external_batch_id' => (string)$row['EXTERNAL_BATCH_ID'],
                'status' => (string)$row['STATUS'],
                'created' => (int)$row['CREATED'],
                'updated' => (int)$row['UPDATED'],
                'skipped' => (int)$row['SKIPPED'],
                'errors' => (int)$row['ERRORS'],
                'dt_create' => (int)$row['DT_CREATE'],
                'dt_update' => (int)$row['DT_UPDATE'],
            ],
            'items' => array_map(static function (array $it): array {
                return [
                    'entity' => (string)$it['ENTITY'],
                    'external_id' => (string)$it['EXTERNAL_ID'],
                    'local_id' => (int)$it['LOCAL_ID'],
                    'action' => (string)$it['ACTION'],
                    'error' => (string)$it['ERROR'],
                ];
            }, ImportBatchesRepository::items($batchId)),
        ];
    }
}
