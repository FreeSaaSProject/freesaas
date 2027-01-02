<?php
declare(strict_types=1);

/** Per-entity cursors (`base_onec_sync_state`) and the run journal (`base_onec_runs`): counts and codes only. */
final class OnecStateRepository
{
    public const RUN_RETENTION_DAYS = 90;

    /** @return array<string,mixed>|null */
    public static function get(int $connectionId, string $entity): ?array
    {
        if (!Database::tableExists('base_onec_sync_state')) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_onec_sync_state WHERE ID_CONNECTION = ? AND ENTITY = ? LIMIT 1');
        $st->execute([$connectionId, $entity]);
        $r = $st->fetch();
        if (!is_array($r)) {
            return null;
        }
        $cursor = json_decode((string)($r['CURSOR_JSON'] ?? ''), true);
        $stats = json_decode((string)($r['STATS_JSON'] ?? ''), true);

        return [
            'entity' => (string)$r['ENTITY'],
            'cursor' => is_array($cursor) ? $cursor : [],
            'data_mode' => (string)$r['DATA_MODE'],
            'last_run_at' => (int)$r['LAST_RUN_AT'],
            'last_ok_at' => (int)$r['LAST_OK_AT'],
            'last_error' => (string)$r['LAST_ERROR'],
            'stats' => is_array($stats) ? $stats : [],
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function all(int $connectionId): array
    {
        if (!Database::tableExists('base_onec_sync_state')) {
            return [];
        }
        $st = Database::pdo()->prepare('SELECT ENTITY FROM base_onec_sync_state WHERE ID_CONNECTION = ? ORDER BY ENTITY');
        $st->execute([$connectionId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $entity) {
            $row = self::get($connectionId, (string)$entity);
            if ($row !== null) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $cursor
     * @param array<string,mixed> $stats
     */
    public static function save(int $connectionId, string $entity, array $cursor, string $dataMode, bool $ok, string $error, array $stats): void
    {
        $now = time();
        $prev = self::get($connectionId, $entity);
        $lastOk = $ok ? $now : (int)($prev['last_ok_at'] ?? 0);
        Database::pdo()->prepare(
            'INSERT INTO base_onec_sync_state (ID_CONNECTION, ENTITY, CURSOR_JSON, DATA_MODE, LAST_RUN_AT, LAST_OK_AT, LAST_ERROR, STATS_JSON)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE CURSOR_JSON = VALUES(CURSOR_JSON), DATA_MODE = VALUES(DATA_MODE), LAST_RUN_AT = VALUES(LAST_RUN_AT),
               LAST_OK_AT = VALUES(LAST_OK_AT), LAST_ERROR = VALUES(LAST_ERROR), STATS_JSON = VALUES(STATS_JSON)'
        )->execute([
            $connectionId, $entity, json_encode($cursor), $dataMode, $now, $lastOk,
            substr(preg_replace('/[^A-Za-z0-9_:. -]/', '', $error) ?? '', 0, 96), json_encode($stats),
        ]);
    }

    /** @param array<string,mixed> $stats */
    public static function saveStats(int $connectionId, string $entity, array $stats): void
    {
        Database::pdo()->prepare('UPDATE base_onec_sync_state SET STATS_JSON = ? WHERE ID_CONNECTION = ? AND ENTITY = ?')
            ->execute([json_encode($stats), $connectionId, $entity]);
    }

    public static function reset(int $connectionId, ?string $entity = null): void
    {
        if (!Database::tableExists('base_onec_sync_state')) {
            return;
        }
        if ($entity === null) {
            Database::pdo()->prepare('DELETE FROM base_onec_sync_state WHERE ID_CONNECTION = ?')->execute([$connectionId]);

            return;
        }
        Database::pdo()->prepare('DELETE FROM base_onec_sync_state WHERE ID_CONNECTION = ? AND ENTITY = ?')->execute([$connectionId, $entity]);
    }

    public static function startRun(int $connectionId, string $kind, string $by, bool $dry, string $mode): int
    {
        if (!Database::tableExists('base_onec_runs')) {
            return 0;
        }
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO base_onec_runs (ID_CONNECTION, KIND, TRIGGERED_BY, DRY_RUN, DATA_MODE, STARTED_AT, STATUS) VALUES (?,?,?,?,?,?,?)'
        )->execute([$connectionId, substr($kind, 0, 16), substr($by, 0, 12), $dry ? 1 : 0, $mode, time(), 'running']);
        $id = (int)$pdo->lastInsertId(); // before the retention DELETE: the id is per statement
        $pdo->prepare('DELETE FROM base_onec_runs WHERE STARTED_AT < ?')->execute([time() - self::RUN_RETENTION_DAYS * 86400]);

        return $id;
    }

    /** @param array<string,mixed> $details */
    public static function finishRun(int $runId, string $status, int $fetched, int $created, int $updated, int $skipped, int $errors, array $details): void
    {
        if ($runId < 1) {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_onec_runs SET FINISHED_AT=?, STATUS=?, FETCHED=?, CREATED=?, UPDATED=?, SKIPPED=?, ERRORS=?, DETAILS_JSON=? WHERE ID=?'
        )->execute([time(), $status, $fetched, $created, $updated, $skipped, $errors, json_encode($details), $runId]);
    }

    /** @return list<array<string,mixed>> */
    public static function runs(int $connectionId = 0, int $limit = 50): array
    {
        if (!Database::tableExists('base_onec_runs')) {
            return [];
        }
        $limit = max(1, min(200, $limit));
        $sql = 'SELECT * FROM base_onec_runs' . ($connectionId > 0 ? ' WHERE ID_CONNECTION = ?' : '') . ' ORDER BY ID DESC LIMIT ' . $limit;
        $st = Database::pdo()->prepare($sql);
        $st->execute($connectionId > 0 ? [$connectionId] : []);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $r) {
            $d = json_decode((string)($r['DETAILS_JSON'] ?? ''), true);
            $out[] = [
                'id' => (int)$r['ID'],
                'connection_id' => (int)$r['ID_CONNECTION'],
                'kind' => (string)$r['KIND'],
                'by' => (string)$r['TRIGGERED_BY'],
                'dry_run' => (int)$r['DRY_RUN'],
                'data_mode' => (string)$r['DATA_MODE'],
                'started_at' => (int)$r['STARTED_AT'],
                'finished_at' => (int)$r['FINISHED_AT'],
                'status' => (string)$r['STATUS'],
                'fetched' => (int)$r['FETCHED'],
                'created' => (int)$r['CREATED'],
                'updated' => (int)$r['UPDATED'],
                'skipped' => (int)$r['SKIPPED'],
                'errors' => (int)$r['ERRORS'],
                'details' => is_array($d) ? $d : [],
            ];
        }

        return $out;
    }
}
