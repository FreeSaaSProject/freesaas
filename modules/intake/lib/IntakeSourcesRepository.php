<?php
declare(strict_types=1);

final class IntakeSourcesRepository
{
    public static function ready(): bool
    {
        return Database::tableExists('base_intake_sources');
    }

    /** @return list<array<string,mixed>> */
    public static function list(): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = Database::pdo()->query(
            'SELECT s.id, s.code, s.name, s.secret, s.enabled, s.created_at,
                    (SELECT COUNT(*) FROM base_intake_requests r WHERE r.source_id = s.id) AS requests_total,
                    (SELECT MAX(r.created_at) FROM base_intake_requests r WHERE r.source_id = s.id) AS last_request_at
             FROM base_intake_sources s
             ORDER BY s.id ASC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return $rows;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT id, code, name, secret, enabled, created_at FROM base_intake_sources WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public static function findByCode(string $code): ?array
    {
        $code = self::normalizeCode($code);
        if ($code === '' || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT id, code, name, secret, enabled, created_at FROM base_intake_sources WHERE code = ? LIMIT 1');
        $st->execute([$code]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return array<int,string> id => name */
    public static function names(): array
    {
        $out = [];
        foreach (self::list() as $r) {
            $out[(int)$r['id']] = (string)$r['name'] !== '' ? (string)$r['name'] : (string)$r['code'];
        }

        return $out;
    }

    public static function normalizeCode(string $code): string
    {
        $code = strtolower(trim($code));

        return preg_match('/^[a-z0-9][a-z0-9_\-]{0,63}$/', $code) === 1 ? $code : '';
    }

    public static function generateSecret(): string
    {
        return bin2hex(random_bytes(24));
    }

    /**
     * @param array<string,mixed> $in code, name, enabled
     * @return array{id:int,secret:string}
     */
    public static function create(array $in): array
    {
        $code = self::normalizeCode((string)($in['code'] ?? ''));
        if ($code === '') {
            throw new InvalidArgumentException(t('intake.err.code'));
        }
        if (self::findByCode($code) !== null) {
            throw new InvalidArgumentException(t('intake.err.code_taken'));
        }
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            $name = $code;
        }
        $secret = self::generateSecret();
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO base_intake_sources (code, name, secret, enabled, created_at) VALUES (?,?,?,?,?)'
        )->execute([
            $code,
            mb_substr($name, 0, 255),
            $secret,
            array_key_exists('enabled', $in) && empty($in['enabled']) ? 0 : 1,
            time(),
        ]);

        return ['id' => (int)$pdo->lastInsertId(), 'secret' => $secret];
    }

    /** @param array<string,mixed> $in name, enabled */
    public static function update(int $id, array $in): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException(t('intake.err.source_not_found'));
        }
        $name = trim((string)($in['name'] ?? $row['name']));
        if ($name === '') {
            $name = (string)$row['code'];
        }
        $enabled = array_key_exists('enabled', $in) ? (!empty($in['enabled']) ? 1 : 0) : (int)$row['enabled'];
        Database::pdo()->prepare('UPDATE base_intake_sources SET name = ?, enabled = ? WHERE id = ?')
            ->execute([mb_substr($name, 0, 255), $enabled, $id]);
    }

    public static function rotateSecret(int $id): string
    {
        if (self::find($id) === null) {
            throw new InvalidArgumentException(t('intake.err.source_not_found'));
        }
        $secret = self::generateSecret();
        Database::pdo()->prepare('UPDATE base_intake_sources SET secret = ? WHERE id = ?')->execute([$secret, $id]);

        return $secret;
    }

    /** Journal rows are kept (source_id stays) so history survives. */
    public static function delete(int $id): void
    {
        if ($id < 1 || !self::ready()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_intake_sources WHERE id = ?')->execute([$id]);
    }

    /** Public base URL for webhook links (config → request host). */
    public static function publicBaseUrl(): string
    {
        $url = rtrim(trim((string)Config::get('intake', 'public_url', '')), '/');
        if ($url !== '') {
            return $url;
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));

        return $scheme . '://' . $host;
    }

    public static function hookUrl(string $code): string
    {
        return self::publicBaseUrl() . '/intake/hook/' . rawurlencode($code);
    }
}
