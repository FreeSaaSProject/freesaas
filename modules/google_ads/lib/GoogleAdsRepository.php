<?php
declare(strict_types=1);

final class GoogleAdsRepository
{
    public static function ready(): bool
    {
        return Database::tableExists('base_google_ads_account') && Database::tableExists('base_google_ads_month');
    }

    /** Digits only: 123-456-7890 → 1234567890 */
    public static function normalizeCustomerId(string $raw): string
    {
        return preg_replace('/\D+/', '', $raw) ?? '';
    }

    /** @return list<array<string,mixed>> */
    public static function listAccounts(): array
    {
        if (!self::ready()) {
            return [];
        }
        $st = Database::pdo()->query('SELECT * FROM base_google_ads_account ORDER BY ID ASC');
        return $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    }

    public static function getAccount(int $id): ?array
    {
        if ($id < 1 || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_google_ads_account WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Resolve the `account_id` of an ingest payload: Google customer id (with or without dashes)
     * first, then the internal numeric account ID.
     */
    public static function resolveAccount($ref): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $digits = self::normalizeCustomerId((string)$ref);
        if ($digits === '') {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_google_ads_account WHERE CUSTOMER_ID = ? LIMIT 1');
        $st->execute([$digits]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $row;
        }
        return strlen($digits) < 10 ? self::getAccount((int)$digits) : null;
    }

    /** @return array{ok:bool,id?:int,error?:string} */
    public static function saveAccount(int $id, array $in): array
    {
        if (!self::ready()) {
            return ['ok' => false, 'error' => 'schema_missing'];
        }
        $cust = self::normalizeCustomerId((string)($in['customer_id'] ?? ''));
        if ($cust === '') {
            return ['ok' => false, 'error' => 'customer_id_required'];
        }
        $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 255);
        $currency = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($in['currency'] ?? GoogleAdsConfig::defaultCurrency())) ?? '');
        $currency = strlen($currency) === 3 ? $currency : GoogleAdsConfig::defaultCurrency();
        $enabled = !array_key_exists('enabled', $in) || !empty($in['enabled']) ? 1 : 0;
        $pdo = Database::pdo();
        $now = time();

        $dup = $pdo->prepare('SELECT ID FROM base_google_ads_account WHERE CUSTOMER_ID = ? AND ID <> ? LIMIT 1');
        $dup->execute([$cust, $id]);
        if ($dup->fetchColumn()) {
            return ['ok' => false, 'error' => 'customer_exists'];
        }
        if ($id > 0 && self::getAccount($id) !== null) {
            $pdo->prepare('UPDATE base_google_ads_account SET CUSTOMER_ID=?, NAME=?, CURRENCY=?, ENABLED=?, UPDATED_AT=? WHERE ID=?')
                ->execute([$cust, $name, $currency, $enabled, $now, $id]);
            return ['ok' => true, 'id' => $id];
        }
        $pdo->prepare(
            'INSERT INTO base_google_ads_account (CUSTOMER_ID, NAME, CURRENCY, ENABLED, CREATED_AT, UPDATED_AT)
             VALUES (?,?,?,?,?,?)'
        )->execute([$cust, $name, $currency, $enabled, $now, $now]);
        return ['ok' => true, 'id' => (int)$pdo->lastInsertId()];
    }

    public static function deleteAccount(int $id): bool
    {
        if ($id < 1 || !self::ready()) {
            return false;
        }
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_google_ads_month WHERE ACCOUNT_ID = ?')->execute([$id]);
        $st = $pdo->prepare('DELETE FROM base_google_ads_account WHERE ID = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    public static function validPeriod(string $period): bool
    {
        return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period);
    }

    /** @return array{ok:bool,error?:string} */
    public static function upsertMonth(int $accountId, string $period, $spend, $clicks, $impressions, string $source = 'script'): array
    {
        if (!self::ready()) {
            return ['ok' => false, 'error' => 'schema_missing'];
        }
        $period = trim($period);
        if (!self::validPeriod($period)) {
            return ['ok' => false, 'error' => 'bad_period'];
        }
        $acc = self::getAccount($accountId);
        if ($acc === null) {
            return ['ok' => false, 'error' => 'account_not_found'];
        }
        $spendStr = str_replace([' ', ','], ['', '.'], (string)$spend);
        if (!is_numeric($spendStr) || (float)$spendStr < 0) {
            return ['ok' => false, 'error' => 'bad_spend'];
        }
        if (!is_numeric((string)$clicks) || !is_numeric((string)$impressions) || (float)$clicks < 0 || (float)$impressions < 0) {
            return ['ok' => false, 'error' => 'bad_counts'];
        }
        $now = time();
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO base_google_ads_month (ACCOUNT_ID, PERIOD, SPEND, CLICKS, IMPRESSIONS, SOURCE, SYNCED_AT)
             VALUES (?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE SPEND=VALUES(SPEND), CLICKS=VALUES(CLICKS), IMPRESSIONS=VALUES(IMPRESSIONS),
                SOURCE=VALUES(SOURCE), SYNCED_AT=VALUES(SYNCED_AT)'
        )->execute([$accountId, $period, round((float)$spendStr, 2), (int)$clicks, (int)$impressions, mb_substr($source, 0, 16), $now]);
        if ($source === 'script') {
            $pdo->prepare('UPDATE base_google_ads_account SET LAST_INGEST_AT=? WHERE ID=?')->execute([$now, $accountId]);
        }
        return ['ok' => true];
    }

    public static function deleteMonth(int $accountId, string $period): bool
    {
        if (!self::ready()) {
            return false;
        }
        $st = Database::pdo()->prepare('DELETE FROM base_google_ads_month WHERE ACCOUNT_ID = ? AND PERIOD = ?');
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
            'SELECT * FROM base_google_ads_month WHERE ACCOUNT_ID = ? ORDER BY PERIOD DESC LIMIT ' . max(1, min(120, $limit))
        );
        $st->execute([$accountId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
