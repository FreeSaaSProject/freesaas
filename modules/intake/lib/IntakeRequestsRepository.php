<?php
declare(strict_types=1);

final class IntakeRequestsRepository
{
    public const STATUS_NEW = 'new';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_ERROR = 'error';

    private const PAYLOAD_MAX = 65535;

    public static function ready(): bool
    {
        return Database::tableExists('base_intake_requests');
    }

    /** @param array<string,mixed> $payload */
    public static function create(int $sourceId, array $payload): int
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_string($json)) {
            $json = '{}';
        }
        if (strlen($json) > self::PAYLOAD_MAX) {
            $json = json_encode(['_truncated' => true, 'preview' => mb_substr($json, 0, 2000)], JSON_UNESCAPED_UNICODE) ?: '{}';
        }
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO base_intake_requests (source_id, status, payload_json, deal_id, client_id, error, created_at)
             VALUES (?,?,?,0,0,?,?)'
        )->execute([$sourceId, self::STATUS_NEW, $json, '', time()]);

        return (int)$pdo->lastInsertId();
    }

    public static function markAccepted(int $id, int $dealId, int $clientId): void
    {
        Database::pdo()->prepare('UPDATE base_intake_requests SET status = ?, deal_id = ?, client_id = ?, error = ? WHERE id = ?')
            ->execute([self::STATUS_ACCEPTED, $dealId, $clientId, '', $id]);
    }

    public static function markError(int $id, string $error, int $clientId = 0): void
    {
        Database::pdo()->prepare('UPDATE base_intake_requests SET status = ?, client_id = ?, error = ? WHERE id = ?')
            ->execute([self::STATUS_ERROR, $clientId, mb_substr($error, 0, 500), $id]);
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_intake_requests WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'r.id',
            'created_at' => 'r.created_at',
            'status' => 'r.status',
            'source_id' => 'r.source_id',
        ];
    }

    /**
     * @param array{source_id?:int,status?:string,order?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::ready()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        $sourceId = (int)($opts['source_id'] ?? 0);
        if ($sourceId > 0) {
            $where[] = 'r.source_id = ?';
            $params[] = $sourceId;
        }
        $status = trim((string)($opts['status'] ?? ''));
        if (in_array($status, [self::STATUS_NEW, self::STATUS_ACCEPTED, self::STATUS_ERROR], true)) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        $sqlWhere = implode(' AND ', $where);
        $pdo = Database::pdo();
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_intake_requests r WHERE {$sqlWhere}");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? '')) ?: 'r.id DESC';
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = "SELECT r.id, r.source_id, r.status, r.payload_json, r.deal_id, r.client_id, r.error, r.created_at,
                       s.code AS source_code, s.name AS source_name
                FROM base_intake_requests r
                LEFT JOIN base_intake_sources s ON s.id = r.source_id
                WHERE {$sqlWhere} ORDER BY {$order}";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);

        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }
}
