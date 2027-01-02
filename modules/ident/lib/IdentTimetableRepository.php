<?php
declare(strict_types=1);

/** Last PostTimeTable payload from IDENT (or the stub fixture). */
final class IdentTimetableRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_ident_timetable');
    }

    /**
     * @param array<string,mixed> $payload
     */
    public static function store(array $payload): void
    {
        if (!self::tableReady()) {
            return;
        }
        $now = time();
        Database::pdo()->prepare(
            'INSERT INTO base_ident_timetable (id, payload_json, received_at)
             VALUES (1, ?, ?)
             ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), received_at = VALUES(received_at)'
        )->execute([
            json_encode($payload, JSON_UNESCAPED_UNICODE),
            $now,
        ]);
    }

    /** @return array<string,mixed>|null */
    public static function latest(): ?array
    {
        if (!self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->query('SELECT payload_json, received_at FROM base_ident_timetable WHERE id = 1 LIMIT 1');
        $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
        if (!is_array($row)) {
            return null;
        }
        $decoded = json_decode((string)($row['payload_json'] ?? ''), true);
        if (!is_array($decoded)) {
            return null;
        }
        $decoded['_received_at'] = (int)($row['received_at'] ?? 0);
        return $decoded;
    }

    public static function receivedAt(): int
    {
        $row = self::latest();
        return $row !== null ? (int)($row['_received_at'] ?? 0) : 0;
    }
}
