<?php
declare(strict_types=1);

final class SmsSendsRepository
{
    public const STATUS_PENDING = 1;
    public const STATUS_SENT = 2;
    public const STATUS_ERROR = 3;
    public const STATUS_SKIPPED = 100;

    public static function tableReady(): bool
    {
        return Database::tableExists('base_sms_sends');
    }

    /** @param array<string,mixed> $opts */
    public static function enqueue(array $opts): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException(t('sms.err.table'));
        }
        $phone = preg_replace('/\D+/', '', (string)($opts['phone'] ?? '')) ?? '';
        $text = trim((string)($opts['text'] ?? ''));
        if ($phone === '' || $text === '') {
            throw new InvalidArgumentException(t('sms.err.phone_text'));
        }
        $dedupe = substr((string)($opts['dedupe_key'] ?? ''), 0, 64);
        if ($dedupe !== '') {
            $st = Database::pdo()->prepare(
                'SELECT ID FROM base_sms_sends WHERE DEDUPE_KEY = ? AND STATUS IN (1,2) LIMIT 1'
            );
            $st->execute([$dedupe]);
            $existing = (int)$st->fetchColumn();
            if ($existing > 0) {
                return $existing;
            }
        }
        $now = time();
        $dtsend = (int)($opts['dtsend'] ?? 0);
        if ($dtsend < 1) {
            $dtsend = $now;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_sms_sends (DTCREATE, DTSEND, STATUS, PHONE, TEXT, PROVIDER, DEDUPE_KEY, CLIENT_ID)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([
            $now, $dtsend, self::STATUS_PENDING, $phone, $text,
            SmsConfig::provider(), $dedupe !== '' ? $dedupe : null, (int)($opts['client_id'] ?? 0),
        ]);
        return (int)Database::pdo()->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public static function claimPending(int $limit): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_sms_sends WHERE STATUS = 1 AND DTSEND <= ? ORDER BY ID ASC LIMIT ' . (int)$limit
        );
        $st->execute([time()]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string,mixed>> */
    public static function listSentForStatus(int $limit): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            "SELECT * FROM base_sms_sends WHERE STATUS = 2 AND PROVIDER_MSG_ID <> '' ORDER BY ID DESC LIMIT " . (int)$limit
        );
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function mark(int $id, int $status, string $error = '', string $msgId = ''): void
    {
        Database::pdo()->prepare(
            'UPDATE base_sms_sends SET STATUS = ?, ERROR = ?, PROVIDER_MSG_ID = IF(? = \'\', PROVIDER_MSG_ID, ?) WHERE ID = ?'
        )->execute([$status, substr($error, 0, 512), $msgId, substr($msgId, 0, 72), $id]);
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_sms_sends WHERE ID = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string,mixed> $f
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $f): array
    {
        if (!self::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        if ((int)($f['status'] ?? 0) > 0) {
            $where[] = 'STATUS = ?';
            $params[] = (int)$f['status'];
        }
        if ((int)($f['client_id'] ?? 0) > 0) {
            $where[] = 'CLIENT_ID = ?';
            $params[] = (int)$f['client_id'];
        }
        $sqlWhere = implode(' AND ', $where);
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_sms_sends WHERE ' . $sqlWhere);
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $limit = max(1, min(200, (int)($f['limit'] ?? 50)));
        $offset = max(0, (int)($f['offset'] ?? 0));
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_sms_sends WHERE ' . $sqlWhere . ' ORDER BY ID DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }
}
