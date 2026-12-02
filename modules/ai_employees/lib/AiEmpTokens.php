<?php
declare(strict_types=1);

/**
 * Runtime tokens for external agent environments (base_ai_emp_tokens).
 * Stored as SHA-256 hashes; the plaintext is shown once at issue time.
 * Revoking a token cuts one environment without touching the employee or its data.
 */
final class AiEmpTokens
{
    public const PREFIX = 'fsae_';
    public const CLIENT_PREFIX = 'ai-employee:';

    /**
     * @return array{id:int,token:string,prefix:string,expires_at:int}
     */
    public static function issue(int $employeeId, int $userId, string $label, int $days, string $scopes, int $actorUserId): array
    {
        $plain = AiEmpSupport::newToken();
        $ttl = AiEmpSupport::int($days, 1, 3650, 180) * 86400;
        $now = AiEmpSupport::now();
        $scopes = trim($scopes) !== '' ? trim($scopes) : 'ops.read ops.write';
        Database::pdo()->prepare(
            'INSERT INTO base_ai_emp_tokens
             (EMPLOYEE_ID, USER_ID, LABEL, TOKEN_PREFIX, TOKEN_HASH, SCOPES, EXPIRES_AT, CREATED_BY, CREATED_AT)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([
            $employeeId,
            $userId,
            AiEmpSupport::str($label, 191),
            substr($plain, 0, 10),
            self::hash($plain),
            AiEmpSupport::str($scopes, 64),
            $now + $ttl,
            $actorUserId,
            $now,
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        AiEmpJournal::add($employeeId, 'state_note', 'Runtime token issued', $label, '', 0, $actorUserId);
        return ['id' => $id, 'token' => $plain, 'prefix' => substr($plain, 0, 10), 'expires_at' => $now + $ttl];
    }

    public static function revoke(int $employeeId, int $tokenId, int $actorUserId): bool
    {
        $st = Database::pdo()->prepare(
            'UPDATE base_ai_emp_tokens SET REVOKED_AT = ? WHERE ID = ? AND EMPLOYEE_ID = ? AND REVOKED_AT = 0'
        );
        $st->execute([AiEmpSupport::now(), $tokenId, $employeeId]);
        $ok = $st->rowCount() > 0;
        if ($ok) {
            AiEmpJournal::add($employeeId, 'state_note', 'Runtime token revoked', '#' . $tokenId, '', 0, $actorUserId);
        }
        return $ok;
    }

    /** @return list<array<string,mixed>> */
    public static function listFor(int $employeeId): array
    {
        if (!Database::tableExists('base_ai_emp_tokens')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID, LABEL, TOKEN_PREFIX, SCOPES, LAST_USED_AT, LAST_IP, EXPIRES_AT, REVOKED_AT, CREATED_AT
             FROM base_ai_emp_tokens WHERE EMPLOYEE_ID = ? ORDER BY ID DESC LIMIT 50'
        );
        $st->execute([$employeeId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** True when the employee has at least one non-revoked, non-expired runtime token. */
    public static function hasActive(int $employeeId): bool
    {
        if ($employeeId < 1 || !Database::tableExists('base_ai_emp_tokens')) {
            return false;
        }
        $now = AiEmpSupport::now();
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM base_ai_emp_tokens
             WHERE EMPLOYEE_ID = ? AND REVOKED_AT = 0 AND (EXPIRES_AT = 0 OR EXPIRES_AT >= ?)
             LIMIT 1'
        );
        $st->execute([$employeeId, $now]);
        return (bool)$st->fetchColumn();
    }

    /**
     * Active token row by plaintext (not revoked, not expired).
     *
     * @return array<string,mixed>|null
     */
    public static function findActive(string $plain): ?array
    {
        if (!str_starts_with($plain, self::PREFIX) || !Database::tableExists('base_ai_emp_tokens')) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_ai_emp_tokens WHERE TOKEN_HASH = ? LIMIT 1');
        $st->execute([self::hash($plain)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $now = AiEmpSupport::now();
        if ((int)$row['REVOKED_AT'] > 0 || ((int)$row['EXPIRES_AT'] > 0 && (int)$row['EXPIRES_AT'] < $now)) {
            return null;
        }
        return $row;
    }

    /** Re-check on every request: a revoked or expired token must stop working immediately. */
    public static function isActiveById(int $tokenId): bool
    {
        $st = Database::pdo()->prepare('SELECT REVOKED_AT, EXPIRES_AT, LAST_USED_AT FROM base_ai_emp_tokens WHERE ID = ? LIMIT 1');
        $st->execute([$tokenId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        $now = AiEmpSupport::now();
        return (int)$row['REVOKED_AT'] === 0 && ((int)$row['EXPIRES_AT'] === 0 || (int)$row['EXPIRES_AT'] >= $now);
    }

    /** Record usage; throttled to one write per minute per token to keep the hot path cheap. */
    public static function touch(int $tokenId, string $ip): void
    {
        $now = AiEmpSupport::now();
        Database::pdo()->prepare(
            'UPDATE base_ai_emp_tokens SET LAST_USED_AT = ?, LAST_IP = ? WHERE ID = ? AND LAST_USED_AT < ?'
        )->execute([$now, mb_substr($ip, 0, 64, 'UTF-8'), $tokenId, $now - 60]);
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
