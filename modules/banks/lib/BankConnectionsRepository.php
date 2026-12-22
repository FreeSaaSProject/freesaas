<?php
declare(strict_types=1);

final class BankConnectionsRepository
{
    public static function ready(): bool
    {
        return Database::tableExists('base_bank_connections');
    }

    /** @return list<array<string,mixed>> */
    public static function listAll(): array
    {
        if (!self::ready()) {
            return [];
        }
        $hasInt = self::hasIntegrationColumn();
        $intCol = $hasInt ? ', ID_INTEGRATION AS integration_id' : ', 0 AS integration_id';
        $rows = Database::pdo()->query(
            'SELECT ID AS id, PROVIDER AS provider, STATUS AS status,
                    EXTERNAL_PARTY AS external_party, CONSENT_ID AS consent_id,
                    LABEL AS label, ID_USER AS user_id, EXPIRES_AT AS expires_at,
                    DT_CREATE AS dt_create, DT_UPDATE AS dt_update,
                    ACCESS_TOKEN AS access_token, REFRESH_TOKEN AS refresh_token, META AS meta'
            . $intCol . '
             FROM base_bank_connections
             ORDER BY DT_UPDATE DESC, ID DESC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(static fn (array $r): array => self::maskRow(self::openRow($r)), $rows);
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id, bool $withSecrets = false): ?array
    {
        if ($id < 1 || !self::ready()) {
            return null;
        }
        $hasInt = self::hasIntegrationColumn();
        $intCol = $hasInt ? ', ID_INTEGRATION AS integration_id' : ', 0 AS integration_id';
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, PROVIDER AS provider, STATUS AS status,
                    ACCESS_TOKEN AS access_token, REFRESH_TOKEN AS refresh_token,
                    EXPIRES_AT AS expires_at, EXTERNAL_PARTY AS external_party,
                    CONSENT_ID AS consent_id, META AS meta, LABEL AS label,
                    ID_USER AS user_id, DT_CREATE AS dt_create, DT_UPDATE AS dt_update'
            . $intCol . '
             FROM base_bank_connections WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row = self::openRow($row);
        return $withSecrets ? $row : self::maskRow($row);
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function create(array $data): int
    {
        $now = time();
        if (self::hasIntegrationColumn()) {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_bank_connections
                 (PROVIDER, ID_INTEGRATION, STATUS, ACCESS_TOKEN, REFRESH_TOKEN, EXPIRES_AT,
                  EXTERNAL_PARTY, CONSENT_ID, META, LABEL, ID_USER, DT_CREATE, DT_UPDATE)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                (string)$data['provider'],
                (int)($data['integration_id'] ?? 0),
                (string)($data['status'] ?? 'pending'),
                self::seal('ACCESS_TOKEN', $data['access_token'] ?? null),
                self::seal('REFRESH_TOKEN', $data['refresh_token'] ?? null),
                (int)($data['expires_at'] ?? 0),
                (string)($data['external_party'] ?? ''),
                (string)($data['consent_id'] ?? ''),
                isset($data['meta']) ? (is_string($data['meta']) ? $data['meta'] : json_encode($data['meta'], JSON_UNESCAPED_UNICODE)) : null,
                (string)($data['label'] ?? ''),
                (int)($data['user_id'] ?? 0),
                $now,
                $now,
            ]);
        } else {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_bank_connections
                 (PROVIDER, STATUS, ACCESS_TOKEN, REFRESH_TOKEN, EXPIRES_AT,
                  EXTERNAL_PARTY, CONSENT_ID, META, LABEL, ID_USER, DT_CREATE, DT_UPDATE)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                (string)$data['provider'],
                (string)($data['status'] ?? 'pending'),
                self::seal('ACCESS_TOKEN', $data['access_token'] ?? null),
                self::seal('REFRESH_TOKEN', $data['refresh_token'] ?? null),
                (int)($data['expires_at'] ?? 0),
                (string)($data['external_party'] ?? ''),
                (string)($data['consent_id'] ?? ''),
                isset($data['meta']) ? (is_string($data['meta']) ? $data['meta'] : json_encode($data['meta'], JSON_UNESCAPED_UNICODE)) : null,
                (string)($data['label'] ?? ''),
                (int)($data['user_id'] ?? 0),
                $now,
                $now,
            ]);
        }
        return (int)Database::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $fields = [];
        $params = [];
        $map = [
            'status' => 'STATUS',
            'access_token' => 'ACCESS_TOKEN',
            'refresh_token' => 'REFRESH_TOKEN',
            'expires_at' => 'EXPIRES_AT',
            'external_party' => 'EXTERNAL_PARTY',
            'consent_id' => 'CONSENT_ID',
            'label' => 'LABEL',
            'integration_id' => 'ID_INTEGRATION',
        ];
        foreach ($map as $k => $col) {
            if (!array_key_exists($k, $data)) {
                continue;
            }
            if ($k === 'integration_id' && !self::hasIntegrationColumn()) {
                continue;
            }
            $fields[] = $col . ' = ?';
            $params[] = ($k === 'access_token' || $k === 'refresh_token') ? self::seal($col, $data[$k] === null ? null : (string)$data[$k]) : $data[$k];
        }
        if (array_key_exists('meta', $data)) {
            $fields[] = 'META = ?';
            $params[] = is_string($data['meta']) ? $data['meta'] : json_encode($data['meta'], JSON_UNESCAPED_UNICODE);
        }
        if ($fields === []) {
            return;
        }
        $fields[] = 'DT_UPDATE = ?';
        $params[] = time();
        $params[] = $id;
        Database::pdo()->prepare(
            'UPDATE base_bank_connections SET ' . implode(', ', $fields) . ' WHERE ID = ?'
        )->execute($params);
    }

    public static function delete(int $id): void
    {
        if ($id < 1 || !self::ready()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_bank_connections WHERE ID = ?')->execute([$id]);
    }

    /** Active connection for a provider (most recently updated). */
    public static function findActiveByProvider(string $provider): ?array
    {
        $provider = BanksConfig::normalizeProvider($provider);
        if ($provider === '' || !self::ready()) {
            return null;
        }
        $hasInt = self::hasIntegrationColumn();
        $intCol = $hasInt ? ', ID_INTEGRATION AS integration_id' : ', 0 AS integration_id';
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, PROVIDER AS provider, STATUS AS status,
                    EXTERNAL_PARTY AS external_party, CONSENT_ID AS consent_id,
                    LABEL AS label, ID_USER AS user_id, EXPIRES_AT AS expires_at,
                    DT_CREATE AS dt_create, DT_UPDATE AS dt_update, META AS meta'
            . $intCol . '
             FROM base_bank_connections
             WHERE PROVIDER = ? AND STATUS = ?
             ORDER BY DT_UPDATE DESC, ID DESC
             LIMIT 1'
        );
        $st->execute([$provider, 'active']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Drop connection + its bank account links + tx_map rows for this connection.
     * Does not touch ledger accounts, banks.ini, or mTLS files under banks-certs/.
     */
    public static function deleteWithDeps(int $id): void
    {
        if ($id < 1 || !self::ready()) {
            return;
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            if (Database::tableExists('base_bank_tx_map')) {
                $pdo->prepare('DELETE FROM base_bank_tx_map WHERE ID_CONNECTION = ?')->execute([$id]);
            }
            if (Database::tableExists('base_bank_account_links')) {
                $pdo->prepare('DELETE FROM base_bank_account_links WHERE ID_CONNECTION = ?')->execute([$id]);
            }
            $pdo->prepare('DELETE FROM base_bank_connections WHERE ID = ?')->execute([$id]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function hasIntegrationColumn(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        if (!self::ready()) {
            return $cached = false;
        }
        try {
            $cols = Database::pdo()->query('SHOW COLUMNS FROM base_bank_connections LIKE \'ID_INTEGRATION\'')->fetchAll();
            $cached = $cols !== [];
        } catch (Throwable $e) {
            $cached = false;
        }
        return $cached;
    }

    private static function seal(string $column, ?string $value): ?string
    {
        return Secrets::protectDb($value, 'base_bank_connections', $column);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function openRow(array $row): array
    {
        return Secrets::openRow($row, 'base_bank_connections', ['access_token' => 'ACCESS_TOKEN', 'refresh_token' => 'REFRESH_TOKEN']);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function maskRow(array $row): array
    {
        $at = (string)($row['access_token'] ?? '');
        $rt = (string)($row['refresh_token'] ?? '');
        unset($row['access_token'], $row['refresh_token']);
        $row['has_access_token'] = $at !== '';
        $row['has_refresh_token'] = $rt !== '';
        $row['token_mask'] = $at !== '' ? (mb_substr($at, 0, 4) . '…' . mb_substr($at, -4)) : '';
        $row['integration_id'] = (int)($row['integration_id'] ?? 0);
        return $row;
    }
}
