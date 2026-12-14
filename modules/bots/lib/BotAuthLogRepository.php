<?php
declare(strict_types=1);

/**
 * Capped journal of bot link/auth attempts (phone / link-code).
 * Keeps the last MAX_ROWS and drops older than TTL — for ops debug, not analytics.
 */
final class BotAuthLogRepository
{
    public const MAX_ROWS = 200;

    public const TTL_SECONDS = 1209600; // 14 days

    public static function tableReady(): bool
    {
        return Database::tableExists('base_bot_auth_log');
    }

    /**
     * @param array{
     *   audience?:string,
     *   platform?:string,
     *   bot_code?:string,
     *   chat_id?:string,
     *   outcome:string,
     *   phone?:string,
     *   detail?:string
     * } $row
     */
    public static function add(array $row): void
    {
        if (!self::tableReady()) {
            return;
        }
        $outcome = substr(trim((string)($row['outcome'] ?? '')), 0, 32);
        if ($outcome === '') {
            return;
        }
        try {
            Database::pdo()->prepare(
                'INSERT INTO base_bot_auth_log
                    (created_at, audience, platform, bot_code, chat_id, outcome, phone, detail)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                time(),
                substr(strtolower(trim((string)($row['audience'] ?? ''))), 0, 16),
                substr(strtolower(trim((string)($row['platform'] ?? ''))), 0, 16),
                substr(strtolower(trim((string)($row['bot_code'] ?? ''))), 0, 16),
                substr(trim((string)($row['chat_id'] ?? '')), 0, 64),
                $outcome,
                substr(trim((string)($row['phone'] ?? '')), 0, 16),
                substr(trim((string)($row['detail'] ?? '')), 0, 191),
            ]);
            if (random_int(1, 10) === 1) {
                self::prune();
            }
        } catch (Throwable $e) {
            error_log('[bots.auth_log] ' . $e->getMessage());
        }
    }

    /** @return list<array<string,mixed>> */
    public static function recent(int $limit = 50): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $limit = max(1, min(200, $limit));
        $st = Database::pdo()->query(
            'SELECT id, created_at, audience, platform, bot_code, chat_id, outcome, phone, detail
             FROM base_bot_auth_log
             ORDER BY id DESC
             LIMIT ' . $limit
        );
        if ($st === false) {
            return [];
        }
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    public static function prune(): void
    {
        if (!self::tableReady()) {
            return;
        }
        $pdo = Database::pdo();
        $cut = time() - self::TTL_SECONDS;
        $pdo->prepare('DELETE FROM base_bot_auth_log WHERE created_at < ?')->execute([$cut]);
        $count = (int)$pdo->query('SELECT COUNT(*) FROM base_bot_auth_log')->fetchColumn();
        if ($count <= self::MAX_ROWS) {
            return;
        }
        $drop = $count - self::MAX_ROWS;
        $pdo->exec('DELETE FROM base_bot_auth_log ORDER BY id ASC LIMIT ' . (int)$drop);
    }

    /**
     * Hint when exact enabled match failed: disabled row or soft digit match.
     * Helps catch «same number» stored as +7 (999) … vs 7999….
     */
    public static function staffPhoneHint(string $tel): string
    {
        return self::entityPhoneHint('base_users', $tel);
    }

    public static function clientPhoneHint(string $tel): string
    {
        return self::entityPhoneHint('base_clients', $tel);
    }

    private static function entityPhoneHint(string $table, string $tel): string
    {
        if ($tel === '' || !Database::tableExists($table)) {
            return '';
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            "SELECT id, name, tel, enabled FROM `{$table}` WHERE tel = ? LIMIT 1"
        );
        $st->execute([$tel]);
        $exact = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($exact)) {
            $en = (string)($exact['enabled'] ?? '') === '1' ? 'on' : 'off';
            return sprintf(
                'exact#%d %s tel=%s',
                (int)$exact['id'],
                $en,
                trim((string)($exact['tel'] ?? ''))
            );
        }
        $last10 = strlen($tel) >= 10 ? substr($tel, -10) : $tel;
        if ($last10 === '') {
            return '';
        }
        $st = $pdo->prepare(
            "SELECT id, name, tel, enabled FROM `{$table}` WHERE tel LIKE ? ORDER BY enabled DESC, id ASC LIMIT 5"
        );
        $st->execute(['%' . $last10 . '%']);
        $bits = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $stored = trim((string)($row['tel'] ?? ''));
            $norm = class_exists('BotIdentity', false) ? BotIdentity::normalizePhone($stored) : null;
            if ($norm === $tel) {
                $en = (string)($row['enabled'] ?? '') === '1' ? 'on' : 'off';
                $bits[] = sprintf('fmt#%d %s tel=%s', (int)$row['id'], $en, $stored);
            } else {
                $bits[] = sprintf('soft#%d tel=%s', (int)$row['id'], $stored !== '' ? $stored : '∅');
            }
        }
        return $bits === [] ? '' : implode('; ', $bits);
    }
}
