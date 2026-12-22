<?php
declare(strict_types=1);

final class ImportBatchesRepository
{
    public const STATUS_DRY_RUN = 'dry_run';
    public const STATUS_APPLIED = 'applied';
    public const STATUS_ROLLED_BACK = 'rolled_back';
    public const STATUS_FAILED = 'failed';

    public static function tableReady(): bool
    {
        return Database::tableExists('base_import_batches')
            && Database::tableExists('base_import_batch_items');
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_import_batches WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    public static function findByExternal(string $source, string $externalBatchId): ?array
    {
        if (!self::tableReady() || $source === '' || $externalBatchId === '') {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_import_batches WHERE SOURCE = ? AND EXTERNAL_BATCH_ID = ? LIMIT 1'
        );
        $st->execute([$source, $externalBatchId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function create(array $data): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException('import batches table missing');
        }
        $now = time();
        Database::pdo()->prepare(
            'INSERT INTO base_import_batches
             (SOURCE, TENANT, EXTERNAL_BATCH_ID, STATUS, CREATED, UPDATED, SKIPPED, ERRORS, META_JSON, DT_CREATE, DT_UPDATE, ID_USER)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            (string)($data['source'] ?? ''),
            (string)($data['tenant'] ?? ''),
            (string)($data['external_batch_id'] ?? ''),
            (string)($data['status'] ?? self::STATUS_DRY_RUN),
            (int)($data['created'] ?? 0),
            (int)($data['updated'] ?? 0),
            (int)($data['skipped'] ?? 0),
            (int)($data['errors'] ?? 0),
            isset($data['meta']) ? (json_encode($data['meta'], JSON_UNESCAPED_UNICODE) ?: null) : null,
            $now,
            $now,
            (int)($data['user_id'] ?? 0),
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        if (!empty($data['pseudo']) && Database::columnExists('base_import_batches', 'PSEUDO')) {
            Database::pdo()->prepare('UPDATE base_import_batches SET PSEUDO = 1 WHERE ID = ?')->execute([$id]);
        }
        return $id;
    }

    /**
     * @param array{created?:int,updated?:int,skipped?:int,errors?:int,status?:string,meta?:array} $data
     */
    public static function updateStats(int $id, array $data): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        $sets = ['DT_UPDATE = ?'];
        $params = [time()];
        foreach (['CREATED' => 'created', 'UPDATED' => 'updated', 'SKIPPED' => 'skipped', 'ERRORS' => 'errors', 'STATUS' => 'status'] as $col => $key) {
            if (array_key_exists($key, $data)) {
                $sets[] = $col . ' = ?';
                $params[] = $data[$key];
            }
        }
        if (isset($data['meta']) && is_array($data['meta'])) {
            $sets[] = 'META_JSON = ?';
            $params[] = json_encode($data['meta'], JSON_UNESCAPED_UNICODE) ?: '{}';
        }
        $params[] = $id;
        Database::pdo()->prepare('UPDATE base_import_batches SET ' . implode(', ', $sets) . ' WHERE ID = ?')
            ->execute($params);
    }

    /**
     * @param array<string,mixed> $item
     */
    public static function addItem(int $batchId, array $item): int
    {
        if ($batchId < 1 || !self::tableReady()) {
            return 0;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_import_batch_items
             (ID_BATCH, ENTITY, EXTERNAL_ID, LOCAL_ID, ACTION, PAYLOAD_JSON, ERROR)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([
            $batchId,
            (string)($item['entity'] ?? ''),
            (string)($item['external_id'] ?? ''),
            (int)($item['local_id'] ?? 0),
            (string)($item['action'] ?? 'skip'),
            isset($item['payload']) ? (json_encode($item['payload'], JSON_UNESCAPED_UNICODE) ?: null) : null,
            mb_substr((string)($item['error'] ?? ''), 0, 512),
        ]);
        return (int)Database::pdo()->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public static function items(int $batchId): array
    {
        if ($batchId < 1 || !self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_import_batch_items WHERE ID_BATCH = ? ORDER BY ID ASC'
        );
        $st->execute([$batchId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array{q?:string,source?:string,status?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        $source = trim((string)($opts['source'] ?? ''));
        if ($source !== '') {
            $where[] = 'SOURCE = ?';
            $params[] = $source;
        }
        $status = trim((string)($opts['status'] ?? ''));
        if ($status !== '') {
            $where[] = 'STATUS = ?';
            $params[] = $status;
        }
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(EXTERNAL_BATCH_ID LIKE ? OR CAST(ID AS CHAR) = ?)';
            $params[] = '%' . $q . '%';
            $params[] = $q;
        }
        $sqlWhere = implode(' AND ', $where);
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_import_batches WHERE ' . $sqlWhere);
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $limit = max(1, min(200, (int)($opts['limit'] ?? 50)));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_import_batches WHERE ' . $sqlWhere
            . ' ORDER BY ID DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }
}
