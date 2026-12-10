<?php
declare(strict_types=1);

final class TimetrackDeviceAuth
{
    public const TOKEN_PREFIX = 'fstt_';

    /**
     * @return array{id:int, token:string, prefix:string}
     */
    public static function createDevice(int $userId, string $deviceId, string $label, string $source, int $actorUserId): array
    {
        $deviceId = trim($deviceId);
        if ($deviceId === '') {
            throw new InvalidArgumentException(t('timetrack.err.device_id_required'));
        }
        $plain = self::TOKEN_PREFIX . bin2hex(random_bytes(24));
        $prefix = substr($plain, 0, 12);
        $hash = hash('sha256', $plain);
        $now = gmdate('Y-m-d H:i:s');

        $stmt = Database::pdo()->prepare(
            'INSERT INTO base_timetrack_devices (USER_ID, DEVICE_ID, LABEL, SOURCE, TOKEN_PREFIX, TOKEN_HASH, ENABLED, SEND_TITLES, CREATED_BY, CREATED_AT)
             VALUES (?, ?, ?, ?, ?, ?, 1, 1, ?, ?)'
        );
        $stmt->execute([
            $userId,
            substr($deviceId, 0, 64),
            mb_substr(trim($label) !== '' ? trim($label) : $deviceId, 0, 120, 'UTF-8'),
            substr(trim($source) !== '' ? trim($source) : 'cursor', 0, 32),
            $prefix,
            $hash,
            $actorUserId,
            $now,
        ]);

        return [
            'id' => (int)Database::pdo()->lastInsertId(),
            'token' => $plain,
            'prefix' => $prefix,
        ];
    }

    public static function revokeDevice(int $id): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = Database::pdo()->prepare('UPDATE base_timetrack_devices SET ENABLED = 0, REVOKED_AT = ? WHERE ID = ?');
        $stmt->execute([$now, $id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listDevices(?int $userId = null): array
    {
        if ($userId !== null && $userId > 0) {
            $stmt = Database::pdo()->prepare('SELECT * FROM base_timetrack_devices WHERE USER_ID = ? ORDER BY ID DESC');
            $stmt->execute([$userId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $stmt = Database::pdo()->query('SELECT * FROM base_timetrack_devices ORDER BY ID DESC');
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function extractTokenFromRequest(): string
    {
        $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($auth), $m) === 1) {
            return trim($m[1]);
        }
        $hdr = trim((string)($_SERVER['HTTP_X_TIMETRACK_TOKEN'] ?? ''));
        return $hdr;
    }

    /**
     * Strictly resolves a device token (fstt_*). Never accepts app.agent_token or session.
     *
     * @return array<string,mixed>|null
     */
    public static function authenticate(?string $plainToken = null): ?array
    {
        $token = $plainToken !== null ? trim($plainToken) : self::extractTokenFromRequest();
        if ($token === '' || strpos($token, self::TOKEN_PREFIX) !== 0) {
            return null;
        }
        $hash = hash('sha256', $token);
        $stmt = Database::pdo()->prepare('SELECT * FROM base_timetrack_devices WHERE TOKEN_HASH = ? AND ENABLED = 1 AND REVOKED_AT IS NULL LIMIT 1');
        $stmt->execute([$hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $now = gmdate('Y-m-d H:i:s');
        Database::pdo()->prepare('UPDATE base_timetrack_devices SET LAST_SEEN_AT = ? WHERE ID = ?')->execute([$now, (int)$row['ID']]);
        return $row;
    }

    public static function recordIngestResult(int $deviceRowId, int $acceptedCount, ?string $error = null): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = Database::pdo()->prepare(
            'UPDATE base_timetrack_devices
             SET LAST_SEEN_AT = ?, LAST_INGEST_AT = ?, EVENTS_ACCEPTED = EVENTS_ACCEPTED + ?, LAST_ERROR = ?
             WHERE ID = ?'
        );
        $stmt->execute([$now, $now, max(0, $acceptedCount), $error !== null ? substr($error, 0, 255) : null, $deviceRowId]);
    }
}
