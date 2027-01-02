<?php
declare(strict_types=1);

/** Latest Adenta web-script snapshot: patients, visits and payments. */
final class AdentaJournalRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_adenta_journal');
    }

    /**
     * @param array<string,mixed> $payload
     */
    public static function store(array $payload): void
    {
        if (!self::tableReady()) {
            return;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_adenta_journal (id, payload_json, received_at)
             VALUES (1, ?, ?)
             ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), received_at = VALUES(received_at)'
        )->execute([
            json_encode($payload, JSON_UNESCAPED_UNICODE),
            time(),
        ]);
    }

    /** @return array<string,mixed>|null */
    public static function latest(): ?array
    {
        if (!self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->query('SELECT payload_json, received_at FROM base_adenta_journal WHERE id = 1 LIMIT 1');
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

    /**
     * @param array<string,mixed> $event
     */
    public static function applyEvent(array $event): void
    {
        $snap = self::latest() ?? AdentaMockTransport::emptySnapshot();
        unset($snap['_received_at']);
        $journal = (string)($event['journal'] ?? '');
        $ext = trim((string)($event['id'] ?? ''));
        if ($journal === '' || $ext === '') {
            return;
        }
        $action = (int)($event['action'] ?? 1);
        $key = $journal === 'payments' ? 'payments' : ($journal === 'visits' ? 'visits' : 'patients');
        $rows = is_array($snap[$key] ?? null) ? $snap[$key] : [];
        $next = [];
        $found = false;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (trim((string)($row['id'] ?? '')) !== $ext) {
                $next[] = $row;
                continue;
            }
            $found = true;
            if ($action === 3) {
                continue;
            }
            $next[] = $event + $row;
        }
        if (!$found && $action !== 3) {
            $next[] = $event;
        }
        $snap[$key] = $next;
        self::store($snap);
    }
}
