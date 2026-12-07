<?php
declare(strict_types=1);

/**
 * Narrow DPS revision journal for rollback (RM-11). Not cleared on period lock.
 */
final class LedgerMoveRevisionsRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_ledger_move_revisions');
    }

    /**
     * Snapshot current move row (incl. splits) and insert a revision.
     *
     * @param array<string,mixed>|null $snapshot Prefetch; null = load via find()
     */
    public static function record(int $moveId, string $action, ?array $snapshot = null): int
    {
        if ($moveId < 1 || !self::tableReady()) {
            return 0;
        }
        $action = strtolower(trim($action));
        if (!in_array($action, ['update', 'delete', 'restore'], true)) {
            $action = 'update';
        }
        if ($snapshot === null) {
            $snapshot = LedgerMovesRepository::find($moveId);
        }
        if ($snapshot === null) {
            return 0;
        }
        $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = '{}';
        }
        $st = Database::pdo()->prepare(
            'INSERT INTO base_ledger_move_revisions
             (ID_MOVE, DT, ID_USER, ACTION, SNAPSHOT_JSON, REVERTED)
             VALUES (?, ?, ?, ?, ?, 0)'
        );
        $st->execute([$moveId, time(), Auth::userId() ?: 0, $action, $json]);
        return (int)Database::pdo()->lastInsertId();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listForMove(int $moveId, int $limit = 20): array
    {
        if ($moveId < 1 || !self::tableReady()) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_MOVE AS move_id, DT AS dt, ID_USER AS user_id,
                    ACTION AS action, SNAPSHOT_JSON AS snapshot_json, REVERTED AS reverted
             FROM base_ledger_move_revisions
             WHERE ID_MOVE = ?
             ORDER BY ID DESC
             LIMIT ' . $limit
        );
        $st->execute([$moveId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[] = [
                'id' => (int)$r['id'],
                'move_id' => (int)$r['move_id'],
                'dt' => (int)$r['dt'],
                'user_id' => (int)$r['user_id'],
                'action' => (string)$r['action'],
                'reverted' => (int)$r['reverted'] > 0,
                'snapshot' => self::decodeSnapshot((string)($r['snapshot_json'] ?? '')),
            ];
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_MOVE AS move_id, DT AS dt, ID_USER AS user_id,
                    ACTION AS action, SNAPSHOT_JSON AS snapshot_json, REVERTED AS reverted
             FROM base_ledger_move_revisions WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        return [
            'id' => (int)$r['id'],
            'move_id' => (int)$r['move_id'],
            'dt' => (int)$r['dt'],
            'user_id' => (int)$r['user_id'],
            'action' => (string)$r['action'],
            'reverted' => (int)$r['reverted'] > 0,
            'snapshot' => self::decodeSnapshot((string)($r['snapshot_json'] ?? '')),
        ];
    }

    /**
     * Restore move to the revision snapshot. Period must be open.
     *
     * @throws InvalidArgumentException
     */
    public static function restore(int $revisionId): void
    {
        $rev = self::find($revisionId);
        if ($rev === null) {
            throw new InvalidArgumentException(t('ledger.revisions.err.not_found'));
        }
        $snap = is_array($rev['snapshot'] ?? null) ? $rev['snapshot'] : null;
        if ($snap === null || (int)($snap['id'] ?? 0) < 1) {
            throw new InvalidArgumentException(t('ledger.revisions.err.bad_snapshot'));
        }
        $moveId = (int)$rev['move_id'];
        $current = LedgerMovesRepository::find($moveId);
        // Soft-deleted moves still exist; find() returns them with deleted=1.
        if ($current === null) {
            throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $moveId]));
        }

        $accountId = (int)($snap['account_id'] ?? $current['account_id'] ?? 0);
        $dt = (int)($snap['dt'] ?? $current['dt'] ?? 0);
        LedgerAccountAcl::assertCanWrite($accountId);
        PeriodLockGuard::assertWritable($accountId, $dt);
        PeriodLockGuard::assertMoveWritable($current, $accountId, $dt);

        // Record current state as restore revision, then apply snapshot.
        self::record($moveId, 'restore', $current);
        LedgerMovesRepository::restoreFromSnapshot($moveId, $snap);

        Database::pdo()->prepare(
            'UPDATE base_ledger_move_revisions SET REVERTED = 1 WHERE ID = ?'
        )->execute([$revisionId]);
    }

    /** @return array<string,mixed>|null */
    private static function decodeSnapshot(string $json): ?array
    {
        if ($json === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }
}
