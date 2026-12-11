<?php
declare(strict_types=1);

/**
 * Persistence for tracked Saby items (base_saby_items).
 */
final class SabyItemsRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_saby_items');
    }

    /** @return array<string, mixed>|null */
    public static function findByKey(string $kind, string $externalId): ?array
    {
        if (!self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_saby_items WHERE KIND = ? AND EXTERNAL_ID = ? LIMIT 1'
        );
        $st->execute([$kind, $externalId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return list<array<string, mixed>> */
    public static function listActive(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return Database::pdo()->query(
            'SELECT * FROM base_saby_items WHERE ACTIVE = 1 ORDER BY ID ASC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array{active:int, total:int} */
    public static function counts(): array
    {
        if (!self::tableReady()) {
            return ['active' => 0, 'total' => 0];
        }
        $row = Database::pdo()->query(
            'SELECT COUNT(*) AS total, SUM(CASE WHEN ACTIVE = 1 THEN 1 ELSE 0 END) AS active FROM base_saby_items'
        )->fetch(PDO::FETCH_ASSOC);
        return [
            'active' => (int)($row['active'] ?? 0),
            'total' => (int)($row['total'] ?? 0),
        ];
    }

    public static function upsertActive(
        string $kind,
        string $externalId,
        string $hash,
        int $commentId,
        string $url,
        int $now
    ): void {
        if (!self::tableReady()) {
            return;
        }
        $st = Database::pdo()->prepare(
            'INSERT INTO base_saby_items (KIND, EXTERNAL_ID, HASH, COMMENT_ID, ACTIVE, URL, DT_FIRST, DT_SEEN, DT_CLOSED)
             VALUES (?, ?, ?, ?, 1, ?, ?, ?, 0)
             ON DUPLICATE KEY UPDATE
               HASH = VALUES(HASH),
               COMMENT_ID = VALUES(COMMENT_ID),
               ACTIVE = 1,
               URL = VALUES(URL),
               DT_SEEN = VALUES(DT_SEEN),
               DT_CLOSED = 0'
        );
        $st->execute([$kind, $externalId, $hash, $commentId, mb_substr($url, 0, 512), $now, $now]);
    }

    public static function touchSeen(int $id, int $now): void
    {
        if (!self::tableReady() || $id < 1) {
            return;
        }
        Database::pdo()->prepare('UPDATE base_saby_items SET DT_SEEN = ? WHERE ID = ?')->execute([$now, $id]);
    }

    public static function markClosed(int $id, int $now): void
    {
        if (!self::tableReady() || $id < 1) {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_saby_items SET ACTIVE = 0, DT_CLOSED = ? WHERE ID = ?'
        )->execute([$now, $id]);
    }
}
