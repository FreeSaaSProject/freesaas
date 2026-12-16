<?php
declare(strict_types=1);

final class YandexDirectRepository
{
    public static function ready(): bool
    {
        return Database::tableExists('base_yandex_direct_account') && Database::tableExists('base_yandex_direct_month');
    }

    /** @return list<array<string,mixed>> */
    public static function listAccounts(): array
    {
        if (!self::ready()) {
            return [];
        }
        $st = Database::pdo()->query('SELECT * FROM base_yandex_direct_account ORDER BY ID ASC');
        return $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    }

    public static function getAccount(int $id): ?array
    {
        if ($id < 1 || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_yandex_direct_account WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Create or update an account. Empty token keeps the stored one.
     *
     * @return array{ok:bool,id?:int,error?:string}
     */
    public static function saveAccount(int $id, array $in): array
    {
        if (!self::ready()) {
            return ['ok' => false, 'error' => 'schema_missing'];
        }
        $login = mb_substr(trim((string)($in['login'] ?? '')), 0, 128);
        if ($login === '') {
            return ['ok' => false, 'error' => 'login_required'];
        }
        $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 255);
        $currency = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($in['currency'] ?? 'RUB')) ?? 'RUB');
        $currency = strlen($currency) === 3 ? $currency : 'RUB';
        $enabled = !array_key_exists('enabled', $in) || !empty($in['enabled']) ? 1 : 0;
        $token = trim((string)($in['token'] ?? ''));
        $pdo = Database::pdo();
        $now = time();

        $dup = $pdo->prepare('SELECT ID FROM base_yandex_direct_account WHERE LOGIN = ? AND ID <> ? LIMIT 1');
        $dup->execute([$login, $id]);
        if ($dup->fetchColumn()) {
            return ['ok' => false, 'error' => 'login_exists'];
        }

        if ($id > 0 && self::getAccount($id) !== null) {
            $sql = 'UPDATE base_yandex_direct_account SET LOGIN=?, NAME=?, CURRENCY=?, ENABLED=?, UPDATED_AT=?';
            $args = [$login, $name, $currency, $enabled, $now];
            if ($token !== '') {
                $sql .= ', TOKEN_ENCRYPTED=?';
                $args[] = YandexDirectConfig::encrypt($token);
            }
            $sql .= ' WHERE ID=?';
            $args[] = $id;
            $pdo->prepare($sql)->execute($args);
            return ['ok' => true, 'id' => $id];
        }

        $pdo->prepare(
            'INSERT INTO base_yandex_direct_account
             (LOGIN, NAME, CURRENCY, TOKEN_ENCRYPTED, ENABLED, CREATED_AT, UPDATED_AT)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([$login, $name, $currency, YandexDirectConfig::encrypt($token), $enabled, $now, $now]);
        return ['ok' => true, 'id' => (int)$pdo->lastInsertId()];
    }

    public static function deleteAccount(int $id): bool
    {
        if ($id < 1 || !self::ready()) {
            return false;
        }
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_yandex_direct_month WHERE ACCOUNT_ID = ?')->execute([$id]);
        $st = $pdo->prepare('DELETE FROM base_yandex_direct_account WHERE ID = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    public static function tokenFor(array $account): string
    {
        $t = YandexDirectConfig::decrypt((string)($account['TOKEN_ENCRYPTED'] ?? ''));
        return $t !== '' ? $t : YandexDirectConfig::fallbackToken();
    }

    public static function markSync(int $accountId, bool $ok, string $message): void
    {
        if (!self::ready()) {
            return;
        }
        $msg = mb_substr($message, 0, 255);
        if ($ok) {
            Database::pdo()->prepare('UPDATE base_yandex_direct_account SET LAST_SYNC_AT=?, LAST_SYNC_MSG=? WHERE ID=?')
                ->execute([time(), $msg, $accountId]);
        } else {
            Database::pdo()->prepare('UPDATE base_yandex_direct_account SET LAST_SYNC_MSG=? WHERE ID=?')
                ->execute([$msg, $accountId]);
        }
    }

    public static function validPeriod(string $period): bool
    {
        return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period);
    }

    /**
     * Upsert one month row.
     *
     * @return array{ok:bool,error?:string}
     */
    public static function upsertMonth(int $accountId, string $period, $spend, $clicks, $impressions, string $source = 'manual'): array
    {
        if (!self::ready()) {
            return ['ok' => false, 'error' => 'schema_missing'];
        }
        $period = trim($period);
        if (!self::validPeriod($period)) {
            return ['ok' => false, 'error' => 'bad_period'];
        }
        if (self::getAccount($accountId) === null) {
            return ['ok' => false, 'error' => 'account_not_found'];
        }
        $spendN = is_numeric(str_replace([' ', ','], ['', '.'], (string)$spend))
            ? (float)str_replace([' ', ','], ['', '.'], (string)$spend) : -1.0;
        if ($spendN < 0) {
            return ['ok' => false, 'error' => 'bad_spend'];
        }
        $clicksN = max(0, (int)$clicks);
        $imprN = max(0, (int)$impressions);
        Database::pdo()->prepare(
            'INSERT INTO base_yandex_direct_month (ACCOUNT_ID, PERIOD, SPEND, CLICKS, IMPRESSIONS, SOURCE, SYNCED_AT)
             VALUES (?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE SPEND=VALUES(SPEND), CLICKS=VALUES(CLICKS), IMPRESSIONS=VALUES(IMPRESSIONS),
                SOURCE=VALUES(SOURCE), SYNCED_AT=VALUES(SYNCED_AT)'
        )->execute([$accountId, $period, round($spendN, 2), $clicksN, $imprN, mb_substr($source, 0, 16), time()]);
        return ['ok' => true];
    }

    public static function deleteMonth(int $accountId, string $period): bool
    {
        if (!self::ready()) {
            return false;
        }
        $st = Database::pdo()->prepare('DELETE FROM base_yandex_direct_month WHERE ACCOUNT_ID = ? AND PERIOD = ?');
        $st->execute([$accountId, trim($period)]);
        return $st->rowCount() > 0;
    }

    /** @return list<array<string,mixed>> newest first */
    public static function listMonths(int $accountId, int $limit = 36): array
    {
        if (!self::ready()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_yandex_direct_month WHERE ACCOUNT_ID = ? ORDER BY PERIOD DESC LIMIT ' . max(1, min(120, $limit))
        );
        $st->execute([$accountId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Import CSV/TSV text: `YYYY-MM;spend;clicks;impressions` (delimiter ; , or tab; header row optional).
     *
     * @return array{imported:int,skipped:int,errors:list<string>}
     */
    public static function importCsv(int $accountId, string $text): array
    {
        $out = ['imported' => 0, 'skipped' => 0, 'errors' => []];
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $lines = preg_split('/\R/', trim($text)) ?: [];
        foreach ($lines as $i => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // ; or tab first so a decimal comma (1234,56) survives; plain comma only as a last resort.
            $delim = strpos($line, ';') !== false ? ';' : (strpos($line, "\t") !== false ? "\t" : ',');
            $cols = explode($delim, $line);
            $cols = array_map('trim', $cols);
            if (!self::validPeriod((string)($cols[0] ?? ''))) {
                // Header or garbage row.
                if ($i > 0) {
                    $out['errors'][] = 'line ' . ($i + 1);
                }
                $out['skipped']++;
                continue;
            }
            $r = self::upsertMonth($accountId, $cols[0], $cols[1] ?? '0', $cols[2] ?? 0, $cols[3] ?? 0, 'csv');
            if (!empty($r['ok'])) {
                $out['imported']++;
            } else {
                $out['skipped']++;
                $out['errors'][] = 'line ' . ($i + 1) . ': ' . (string)($r['error'] ?? 'error');
            }
        }
        return $out;
    }
}
