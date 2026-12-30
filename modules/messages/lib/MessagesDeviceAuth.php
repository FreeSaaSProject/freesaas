<?php
declare(strict_types=1);

/** Device tokens for a Mac worker. Prefix fsmg_. Hash only in the database. */
final class MessagesDeviceAuth
{
    public const TOKEN_PREFIX = 'fsmg_';

    /**
     * @return array{id:int, token:string, prefix:string}
     */
    public static function create(int $userId, int $accountId, string $deviceId, string $label): array
    {
        $deviceId = trim($deviceId);
        if ($userId < 1 || $accountId < 1 || $deviceId === '') {
            throw new InvalidArgumentException(t('messages.err.device'));
        }
        if (MessagesRepository::account($userId, $accountId) === null) {
            throw new InvalidArgumentException(t('messages.err.account'));
        }
        if (self::hasActive($userId, $accountId)) {
            throw new InvalidArgumentException(t('messages.err.device_active'));
        }
        $plain = self::TOKEN_PREFIX . bin2hex(random_bytes(24));
        $prefix = substr($plain, 0, 12);
        $now = time();
        $st = Database::pdo()->prepare(
            'INSERT INTO base_messages_devices
                (USER_ID, ACCOUNT_ID, DEVICE_ID, LABEL, TOKEN_PREFIX, TOKEN_HASH, ENABLED, LAST_SEEN_AT, REVOKED_AT, CREATED_AT)
             VALUES (?, ?, ?, ?, ?, ?, 1, 0, 0, ?)'
        );
        $st->execute([
            $userId,
            $accountId,
            substr($deviceId, 0, 64),
            mb_substr(trim($label) !== '' ? trim($label) : $deviceId, 0, 120, 'UTF-8'),
            $prefix,
            hash('sha256', $plain),
            $now,
        ]);
        return [
            'id' => (int)Database::pdo()->lastInsertId(),
            'token' => $plain,
            'prefix' => $prefix,
        ];
    }

    public static function hasActive(int $userId, int $accountId): bool
    {
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_messages_devices
             WHERE USER_ID = ? AND ACCOUNT_ID = ? AND ENABLED = 1 AND REVOKED_AT = 0 LIMIT 1'
        );
        $st->execute([$userId, $accountId]);
        return (int)$st->fetchColumn() > 0;
    }

    public static function revoke(int $userId, int $id): bool
    {
        $st = Database::pdo()->prepare(
            'UPDATE base_messages_devices SET ENABLED = 0, REVOKED_AT = ? WHERE ID = ? AND USER_ID = ? AND REVOKED_AT = 0'
        );
        $st->execute([time(), $id, $userId]);
        return $st->rowCount() > 0;
    }

    /** @return list<array<string,mixed>> */
    public static function listFor(int $userId): array
    {
        $st = Database::pdo()->prepare(
            'SELECT ID, USER_ID, ACCOUNT_ID, DEVICE_ID, LABEL, TOKEN_PREFIX, ENABLED, LAST_SEEN_AT, REVOKED_AT, CREATED_AT
             FROM base_messages_devices WHERE USER_ID = ? ORDER BY ID DESC'
        );
        $st->execute([$userId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function extractToken(): string
    {
        $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($auth), $m) === 1) {
            return trim($m[1]);
        }
        return trim((string)($_SERVER['HTTP_X_MESSAGES_TOKEN'] ?? ''));
    }

    /** @return array<string,mixed>|null */
    public static function authenticate(?string $plain = null): ?array
    {
        $token = $plain !== null ? trim($plain) : self::extractToken();
        if ($token === '' || strpos($token, self::TOKEN_PREFIX) !== 0) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_messages_devices WHERE TOKEN_HASH = ? AND ENABLED = 1 AND REVOKED_AT = 0 LIMIT 1'
        );
        $st->execute([hash('sha256', $token)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        Database::pdo()->prepare('UPDATE base_messages_devices SET LAST_SEEN_AT = ? WHERE ID = ?')
            ->execute([time(), (int)$row['ID']]);
        return $row;
    }
}
