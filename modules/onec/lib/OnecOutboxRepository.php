<?php
declare(strict_types=1);

final class OnecOutboxRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_onec_outbox');
    }

    /** @param array<string,mixed> $payload */
    public static function enqueue(int $connectionId, string $entity, int $localId, string $op, array $payload): void
    {
        if (!self::tableReady() || $connectionId < 1 || $entity === '' || $localId < 1) {
            return;
        }
        $now = time();
        Database::pdo()->prepare(
            'INSERT INTO base_onec_outbox (ID_CONNECTION, ENTITY, LOCAL_ID, OP, PAYLOAD_JSON, STATUS, ATTEMPTS, LAST_ERROR, DT_CREATE, DT_UPDATE)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $connectionId,
            $entity,
            $localId,
            $op !== '' ? $op : 'upsert',
            json_encode($payload, JSON_UNESCAPED_UNICODE),
            'pending',
            0,
            '',
            $now,
            $now,
        ]);
    }

    /** @return list<array<string,mixed>> */
    public static function claimPending(int $connectionId, int $limit = 20): array
    {
        if (!self::tableReady() || $connectionId < 1) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $st = Database::pdo()->prepare(
            "SELECT ID, ID_CONNECTION, ENTITY, LOCAL_ID, OP, PAYLOAD_JSON, ATTEMPTS
             FROM base_onec_outbox WHERE ID_CONNECTION = ? AND STATUS = 'pending' ORDER BY ID ASC LIMIT {$limit}"
        );
        $st->execute([$connectionId]);

        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function markDone(int $id): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare(
            "UPDATE base_onec_outbox SET STATUS = 'done', LAST_ERROR = '', DT_UPDATE = ? WHERE ID = ?"
        )->execute([time(), $id]);
    }

    public static function markError(int $id, string $error): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        $code = substr(preg_replace('/[^a-z0-9_]+/i', '_', $error) ?: 'error', 0, 96);
        Database::pdo()->prepare(
            "UPDATE base_onec_outbox SET STATUS = IF(ATTEMPTS + 1 >= 8, 'error', 'pending'),
             ATTEMPTS = ATTEMPTS + 1, LAST_ERROR = ?, DT_UPDATE = ? WHERE ID = ?"
        )->execute([$code, time(), $id]);
    }

    public static function pendingCount(int $connectionId = 0): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        if ($connectionId > 0) {
            $st = Database::pdo()->prepare("SELECT COUNT(*) FROM base_onec_outbox WHERE ID_CONNECTION = ? AND STATUS = 'pending'");
            $st->execute([$connectionId]);

            return (int)$st->fetchColumn();
        }

        return (int)Database::pdo()->query("SELECT COUNT(*) FROM base_onec_outbox WHERE STATUS = 'pending'")->fetchColumn();
    }

    public static function deleteForConnection(int $connectionId): void
    {
        if ($connectionId < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_onec_outbox WHERE ID_CONNECTION = ?')->execute([$connectionId]);
    }
}
