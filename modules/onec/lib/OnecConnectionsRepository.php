<?php
declare(strict_types=1);

/** `base_onec_connections`. The password is sealed at rest (Secrets) and never leaves this class in clear except for the transport. */
final class OnecConnectionsRepository
{
    private const TABLE = 'base_onec_connections';

    public static function tableReady(): bool
    {
        return Database::tableExists(self::TABLE);
    }

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $out = [];
        foreach (Database::pdo()->query('SELECT * FROM base_onec_connections ORDER BY NAME, ID')->fetchAll() ?: [] as $r) {
            $out[] = self::row($r);
        }

        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_onec_connections WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $r = $st->fetch();

        return is_array($r) ? self::row($r) : null;
    }

    /** @return array<string,mixed>|null */
    public static function findByCode(string $code): ?array
    {
        if ($code === '' || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_onec_connections WHERE CODE = ? LIMIT 1');
        $st->execute([$code]);
        $r = $st->fetch();

        return is_array($r) ? self::row($r) : null;
    }

    /**
     * @param array<string,mixed> $in form/agent input; an empty `password` keeps the stored one
     * @return array{ok:bool,id:int,error:string}
     */
    public static function save(int $id, array $in): array
    {
        $fail = static fn (string $e): array => ['ok' => false, 'id' => $id, 'error' => $e];
        if (!self::tableReady()) {
            return $fail('tables_missing');
        }
        $old = $id > 0 ? self::find($id) : null;
        if ($id > 0 && $old === null) {
            return $fail('not_found');
        }
        $code = strtolower(trim((string)($in['code'] ?? ($old['code'] ?? ''))));
        if (preg_match('/^[a-z0-9][a-z0-9_-]{1,47}$/', $code) !== 1) {
            return $fail('bad_code');
        }
        $dup = self::findByCode($code);
        if ($dup !== null && (int)$dup['id'] !== $id) {
            return $fail('code_taken');
        }
        if ($old !== null && $old['code'] !== $code) {
            return $fail('code_locked'); // the code is the tenant of the id map; changing it would orphan the mapping
        }
        $transport = strtolower(trim((string)($in['transport'] ?? ($old['transport'] ?? 'odata'))));
        if (!in_array($transport, ['odata', 'mock'], true)) {
            return $fail('bad_transport');
        }
        $url = trim((string)($in['base_url'] ?? ($old['base_url'] ?? '')));
        if ($transport === 'odata' && (strncasecmp($url, 'https://', 8) !== 0 || strlen($url) > 500 || preg_match('#\s#', $url) === 1)) {
            return $fail('bad_url');
        }
        $configId = strtolower(trim((string)($in['config_id'] ?? ($old['config_id'] ?? ''))));
        if ($configId !== '' && OnecConfigurations::get($configId) === null) {
            return $fail('unknown_config');
        }
        $password = (string)($in['password'] ?? '');
        $sealed = $old !== null ? self::rawPassword($id) : null;
        if ($password !== '') {
            $sealed = Secrets::protectDb($password, self::TABLE, 'PASSWORD');
        }
        $entities = $in['entities'] ?? ($old['entities'] ?? null);
        $entitiesJson = is_array($entities) ? json_encode(array_values(array_unique(array_map('strval', $entities)))) : null;
        $now = time();
        $vals = [
            trim((string)($in['name'] ?? ($old['name'] ?? ''))) !== '' ? mb_substr(trim((string)($in['name'] ?? $old['name'])), 0, 191) : $code,
            $configId,
            $transport,
            $url,
            mb_substr(trim((string)($in['username'] ?? ($old['username'] ?? ''))), 0, 191),
            $sealed,
            array_key_exists('allow_private', $in) ? (!empty($in['allow_private']) ? 1 : 0) : (int)($old['allow_private'] ?? 0),
            max(10, min(1000, (int)($in['page_size'] ?? ($old['page_size'] ?? 200)))),
            $entitiesJson,
            max(0, (int)($in['ledger_account_id'] ?? ($old['ledger_account_id'] ?? 0))),
            max(0, (int)($in['ledger_type_in'] ?? ($old['ledger_type_in'] ?? 0))),
            max(0, (int)($in['ledger_type_out'] ?? ($old['ledger_type_out'] ?? 0))),
            max(0, (int)($in['ledger_type_refund'] ?? ($old['ledger_type_refund'] ?? 0))),
            array_key_exists('enabled', $in) ? (!empty($in['enabled']) ? 1 : 0) : (int)($old['enabled'] ?? 1),
        ];
        $pdo = Database::pdo();
        if ($id > 0) {
            $pdo->prepare(
                'UPDATE base_onec_connections SET NAME=?, CONFIG_ID=?, TRANSPORT=?, BASE_URL=?, USERNAME=?, PASSWORD=?, ALLOW_PRIVATE=?,
                 PAGE_SIZE=?, ENTITIES=?, LEDGER_ACCOUNT_ID=?, LEDGER_TYPE_IN=?, LEDGER_TYPE_OUT=?, LEDGER_TYPE_REFUND=?, ENABLED=?, DT_UPDATE=? WHERE ID=?'
            )->execute(array_merge($vals, [$now, $id]));

            return ['ok' => true, 'id' => $id, 'error' => ''];
        }
        $pdo->prepare(
            'INSERT INTO base_onec_connections (CODE, NAME, CONFIG_ID, TRANSPORT, BASE_URL, USERNAME, PASSWORD, ALLOW_PRIVATE,
             PAGE_SIZE, ENTITIES, LEDGER_ACCOUNT_ID, LEDGER_TYPE_IN, LEDGER_TYPE_OUT, LEDGER_TYPE_REFUND, ENABLED, DT_CREATE, DT_UPDATE)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute(array_merge([$code], $vals, [$now, $now]));

        return ['ok' => true, 'id' => (int)$pdo->lastInsertId(), 'error' => ''];
    }

    public static function delete(int $id): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_onec_sync_state WHERE ID_CONNECTION = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM base_onec_runs WHERE ID_CONNECTION = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM base_onec_connections WHERE ID = ?')->execute([$id]);
    }

    public static function touchRun(int $id): void
    {
        if ($id > 0 && self::tableReady()) {
            Database::pdo()->prepare('UPDATE base_onec_connections SET LAST_RUN_AT = ? WHERE ID = ?')->execute([time(), $id]);
        }
    }

    /** Clear-text password for the transport only (never put it into a response, log or journal). */
    public static function password(int $id): string
    {
        return (string)Secrets::openDb(self::rawPassword($id), self::TABLE, 'PASSWORD');
    }

    /** What the UI and the agent API may show: no password, only whether one is stored. */
    public static function publicView(array $c): array
    {
        unset($c['password']);

        return $c;
    }

    private static function rawPassword(int $id): ?string
    {
        $st = Database::pdo()->prepare('SELECT PASSWORD FROM base_onec_connections WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $v = $st->fetchColumn();

        return $v === false || $v === null ? null : (string)$v;
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private static function row(array $r): array
    {
        $entities = json_decode((string)($r['ENTITIES'] ?? ''), true);

        return [
            'id' => (int)$r['ID'],
            'code' => (string)$r['CODE'],
            'name' => (string)$r['NAME'],
            'config_id' => (string)$r['CONFIG_ID'],
            'transport' => (string)$r['TRANSPORT'],
            'base_url' => (string)$r['BASE_URL'],
            'username' => (string)$r['USERNAME'],
            'has_password' => (string)($r['PASSWORD'] ?? '') !== '',
            'allow_private' => (int)$r['ALLOW_PRIVATE'],
            'page_size' => (int)$r['PAGE_SIZE'],
            'entities' => is_array($entities) ? array_values(array_map('strval', $entities)) : null,
            'ledger_account_id' => (int)$r['LEDGER_ACCOUNT_ID'],
            'ledger_type_in' => (int)$r['LEDGER_TYPE_IN'],
            'ledger_type_out' => (int)$r['LEDGER_TYPE_OUT'],
            'ledger_type_refund' => (int)$r['LEDGER_TYPE_REFUND'],
            'enabled' => (int)$r['ENABLED'],
            'last_run_at' => (int)$r['LAST_RUN_AT'],
        ];
    }
}
