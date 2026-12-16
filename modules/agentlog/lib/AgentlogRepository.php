<?php
declare(strict_types=1);

/**
 * Journal of external agent / MCP / assistant tool calls (`base_agentlog`).
 */
final class AgentlogRepository
{
    public static function tableReady(): bool
    {
        try {
            return Database::tableExists('base_agentlog');
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function normalizeYmd(string $raw): string
    {
        $s = trim($raw);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return $s;
        }
        return '';
    }

    /**
     * Insert one journal row. Never throws (journaling must not break tool calls).
     *
     * @param array{
     *   user_id?:int, agent_label?:string, op_id?:string, method?:string, path?:string,
     *   side_effect?:string, ok?:bool|int, error_code?:string, meta?:array<string,mixed>, duration_ms?:int
     * } $row
     */
    public static function log(array $row): bool
    {
        try {
            if (!self::tableReady()) {
                return false;
            }
            $side = strtolower((string)($row['side_effect'] ?? 'read')) === 'write' ? 'write' : 'read';
            $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
            $metaJson = $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $st = Database::pdo()->prepare(
                'INSERT INTO base_agentlog
                 (created_at, user_id, agent_label, op_id, method, path, side_effect, ok, error_code, meta_json, duration_ms)
                 VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                max(0, (int)($row['user_id'] ?? 0)),
                self::cut((string)($row['agent_label'] ?? ''), 190),
                self::cut((string)($row['op_id'] ?? ''), 190),
                self::cut(strtoupper((string)($row['method'] ?? '')), 10),
                self::cut((string)($row['path'] ?? ''), 255),
                $side,
                !empty($row['ok']) ? 1 : 0,
                self::cut((string)($row['error_code'] ?? ''), 190),
                is_string($metaJson) ? $metaJson : null,
                max(0, (int)($row['duration_ms'] ?? 0)),
            ]);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @param array{date_from?:string,date_to?:string,user_id?:int,agent?:string,side_effect?:string} $f
     * @return array{0:string,1:list<mixed>}
     */
    private static function where(array $f): array
    {
        $w = [];
        $p = [];
        $from = self::normalizeYmd((string)($f['date_from'] ?? ''));
        $to = self::normalizeYmd((string)($f['date_to'] ?? ''));
        if ($from !== '') {
            $w[] = 'created_at >= ?';
            $p[] = $from . ' 00:00:00';
        }
        if ($to !== '') {
            $w[] = 'created_at <= ?';
            $p[] = $to . ' 23:59:59';
        }
        if ((int)($f['user_id'] ?? 0) > 0) {
            $w[] = 'user_id = ?';
            $p[] = (int)$f['user_id'];
        }
        $agent = trim((string)($f['agent'] ?? ''));
        if ($agent !== '') {
            $w[] = 'agent_label = ?';
            $p[] = $agent;
        }
        $side = (string)($f['side_effect'] ?? '');
        if ($side === 'read' || $side === 'write') {
            $w[] = 'side_effect = ?';
            $p[] = $side;
        }
        return [$w === [] ? '' : ' WHERE ' . implode(' AND ', $w), $p];
    }

    /**
     * @param array<string,mixed> $filters
     * @param array{limit?:int,offset?:int,order_sql?:string} $opts limit 0 = no LIMIT
     * @return array{total:int,items:list<array<string,mixed>>}
     */
    public static function list(array $filters, array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['total' => 0, 'items' => []];
        }
        [$where, $params] = self::where($filters);
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT COUNT(*) FROM base_agentlog' . $where);
        $st->execute($params);
        $total = (int)$st->fetchColumn();

        $order = (string)($opts['order_sql'] ?? 'created_at DESC');
        $order = preg_match('/^[a-z_]+ (ASC|DESC)$/i', $order) ? $order : 'created_at DESC';
        $sql = 'SELECT id, created_at, user_id, agent_label, op_id, method, path, side_effect, ok, error_code, meta_json, duration_ms
                FROM base_agentlog' . $where . ' ORDER BY ' . $order . ', id DESC';
        $limit = max(0, (int)($opts['limit'] ?? 50));
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . max(0, (int)($opts['offset'] ?? 0));
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = [];
        foreach ($st->fetchAll() ?: [] as $r) {
            $meta = null;
            if (is_string($r['meta_json'] ?? null) && $r['meta_json'] !== '') {
                $dec = json_decode($r['meta_json'], true);
                $meta = is_array($dec) ? $dec : null;
            }
            $items[] = [
                'id' => (int)$r['id'],
                'created_at' => (string)$r['created_at'],
                'user_id' => (int)$r['user_id'],
                'agent_label' => (string)$r['agent_label'],
                'op_id' => (string)$r['op_id'],
                'method' => (string)$r['method'],
                'path' => (string)$r['path'],
                'side_effect' => (string)$r['side_effect'],
                'ok' => (int)$r['ok'] === 1,
                'error_code' => (string)$r['error_code'],
                'meta' => $meta,
                'duration_ms' => (int)$r['duration_ms'],
            ];
        }
        return ['total' => $total, 'items' => $items];
    }

    /**
     * Per-staff summary for the filtered window.
     *
     * @param array<string,mixed> $filters
     * @return list<array{user_id:int,calls:int,reads:int,writes:int,errors:int,last_at:string}>
     */
    public static function staffSummary(array $filters): array
    {
        if (!self::tableReady()) {
            return [];
        }
        [$where, $params] = self::where($filters);
        $st = Database::pdo()->prepare(
            "SELECT user_id, COUNT(*) AS calls,
                    SUM(side_effect = 'read') AS `reads`,
                    SUM(side_effect = 'write') AS `writes`,
                    SUM(ok = 0) AS errors,
                    MAX(created_at) AS last_at
             FROM base_agentlog" . $where . ' GROUP BY user_id ORDER BY calls DESC LIMIT 200'
        );
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $r) {
            $out[] = [
                'user_id' => (int)$r['user_id'],
                'calls' => (int)$r['calls'],
                'reads' => (int)$r['reads'],
                'writes' => (int)$r['writes'],
                'errors' => (int)$r['errors'],
                'last_at' => (string)$r['last_at'],
            ];
        }
        return $out;
    }

    /**
     * Distinct ids/labels present in the dataset (ignoring user/agent/side filters — dates only).
     *
     * @param array<string,mixed> $filters
     * @return array{user_ids:list<int>,agents:list<string>}
     */
    public static function filterValues(array $filters): array
    {
        if (!self::tableReady()) {
            return ['user_ids' => [], 'agents' => []];
        }
        [$where, $params] = self::where([
            'date_from' => $filters['date_from'] ?? '',
            'date_to' => $filters['date_to'] ?? '',
        ]);
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT DISTINCT user_id FROM base_agentlog' . $where . ' LIMIT 500');
        $st->execute($params);
        $users = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $st = $pdo->prepare('SELECT DISTINCT agent_label FROM base_agentlog' . $where . ' ORDER BY agent_label LIMIT 500');
        $st->execute($params);
        $agents = array_values(array_filter(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []), static fn (string $a): bool => $a !== ''));
        return ['user_ids' => $users, 'agents' => $agents];
    }

    /** EventBus listener for `agent.tool.executed`. */
    public static function onToolExecuted($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $channel = (string)($payload['channel'] ?? '');
        $clientId = (string)($payload['client_id'] ?? '');
        $label = $channel === 'mcp' ? self::mcpClientLabel($clientId) : ($channel !== '' ? $channel : 'assistant');
        $error = trim((string)($payload['error'] ?? ''));
        $meta = [
            'channel' => $channel,
            'client_id' => $clientId,
            'scope' => (string)($payload['scope'] ?? ''),
            'arg_keys' => is_array($payload['arg_keys'] ?? null) ? array_values($payload['arg_keys']) : [],
        ];
        if ($error !== '') {
            $meta['error'] = self::cut($error, 500);
        }
        self::log([
            'user_id' => (int)($payload['user_id'] ?? 0),
            'agent_label' => $label,
            'op_id' => (string)($payload['op_id'] ?? ''),
            'method' => (string)($payload['method'] ?? ''),
            'path' => (string)($payload['path'] ?? ''),
            'side_effect' => (string)($payload['side_effect'] ?? 'read'),
            'ok' => !empty($payload['ok']),
            'error_code' => $error === '' ? '' : self::errorCode($error),
            'meta' => $meta,
            'duration_ms' => (int)($payload['duration_ms'] ?? 0),
        ]);
        return $payload;
    }

    private static function mcpClientLabel(string $clientId): string
    {
        if ($clientId === '') {
            return 'mcp';
        }
        try {
            if (class_exists('OAuthClientsRepository', false)) {
                $c = OAuthClientsRepository::findByClientId($clientId);
                $name = is_array($c) ? trim((string)($c['name'] ?? $c['client_name'] ?? '')) : '';
                if ($name !== '') {
                    return 'mcp:' . $name;
                }
            }
        } catch (Throwable $e) {
            // fall through
        }
        return 'mcp:' . $clientId;
    }

    /** Short machine-ish code from a human error line. */
    private static function errorCode(string $error): string
    {
        if (preg_match('/^(Missing permission|Missing capability|Tool not permitted or unknown|Route not registered|Missing path argument)/i', $error, $m)) {
            return strtolower(str_replace(' ', '_', $m[1]));
        }
        return 'error';
    }

    private static function cut(string $s, int $max): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($s, 0, $max, 'UTF-8');
        }
        return substr($s, 0, $max);
    }
}
