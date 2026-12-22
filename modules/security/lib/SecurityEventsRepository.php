<?php
declare(strict_types=1);

/**
 * Journal of security events (`base_security_events`).
 * Facts only: who (staff id), when, from which IP, what happened and counts/ids — never content.
 */
final class SecurityEventsRepository
{
    public const DEFAULT_RETENTION_DAYS = 365;

    public static function tableReady(): bool
    {
        try {
            return Database::tableExists('base_security_events');
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function retentionDays(): int
    {
        $d = (int)Config::get('security', 'retention_days', (string)self::DEFAULT_RETENTION_DAYS);

        return $d < 1 ? self::DEFAULT_RETENTION_DAYS : min(3650, $d);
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
     * Insert one row. Never throws: journaling must not break the request that produced the event.
     *
     * @param array{type?:string,severity?:string,user_id?:int,ip?:string,subject?:string,data?:array<string,mixed>} $row
     */
    public static function log(array $row): bool
    {
        try {
            if (!self::tableReady()) {
                return false;
            }
            $type = self::cut((string)($row['type'] ?? ''), 64);
            if ($type === '') {
                return false;
            }
            $sev = (string)($row['severity'] ?? 'info');
            $sev = in_array($sev, ['info', 'warn', 'alert'], true) ? $sev : 'info';
            $data = is_array($row['data'] ?? null) ? self::clean($row['data'], 0) : [];
            $json = $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $subject = (string)($row['subject'] ?? '');
            if ($subject === '') {
                $subject = self::subjectFor($type, $data);
            }
            $st = Database::pdo()->prepare(
                'INSERT INTO base_security_events (created_at, type, severity, user_id, ip, subject, data_json)
                 VALUES (NOW(), ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $type,
                $sev,
                max(0, (int)($row['user_id'] ?? 0)),
                self::cut((string)($row['ip'] ?? ''), 45),
                self::cut($subject, 190),
                is_string($json) ? $json : null,
            ]);

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Keys whose values are never stored (defence at the sink, whatever the emitter passed). */
    private const REDACT_KEY = '/pass|secret|token|api[_-]?key|authorization|cookie|salt/i';

    /**
     * Bounded, redacted copy of an event payload: depth 3, 40 items, 300 chars per string.
     *
     * @param mixed $v
     * @return mixed
     */
    public static function clean($v, int $depth = 0)
    {
        if (is_array($v)) {
            if ($depth >= 3) {
                return '[nested]';
            }
            $out = [];
            $n = 0;
            foreach ($v as $k => $item) {
                if (++$n > 40) {
                    break;
                }
                if (is_string($k) && preg_match(self::REDACT_KEY, $k) === 1) {
                    $out[$k] = '[redacted]';
                    continue;
                }
                $out[$k] = self::clean($item, $depth + 1);
            }

            return $out;
        }
        if (is_string($v)) {
            return self::cut($v, 300);
        }
        if (is_scalar($v) || $v === null) {
            return $v;
        }

        return '[object]';
    }

    /** Short human handle for the list: the entity the event is about. */
    private static function subjectFor(string $type, array $data): string
    {
        foreach (['login', 'target_user_id', 'key', 'module', 'client_id', 'host', 'path'] as $k) {
            if (isset($data[$k]) && $data[$k] !== '' && is_scalar($data[$k])) {
                $v = (string)$data[$k];

                return $k === 'key' && isset($data['section']) ? (string)$data['section'] . '.' . $v : $v;
            }
        }

        return '';
    }

    /**
     * @param array<string,mixed> $f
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
        $sev = (string)($f['severity'] ?? '');
        if (in_array($sev, ['info', 'warn', 'alert'], true)) {
            $w[] = 'severity = ?';
            $p[] = $sev;
        }
        $type = trim((string)($f['type'] ?? ''));
        if ($type !== '') {
            // exact type, or a family prefix written as "auth." / "auth.*"
            $prefix = rtrim($type, '*');
            if (substr($prefix, -1) === '.') {
                $w[] = 'type LIKE ?';
                $p[] = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
            } else {
                $w[] = 'type = ?';
                $p[] = $type;
            }
        }
        if ((int)($f['user_id'] ?? 0) > 0) {
            $w[] = 'user_id = ?';
            $p[] = (int)$f['user_id'];
        }

        return [$w === [] ? '' : ' WHERE ' . implode(' AND ', $w), $p];
    }

    /**
     * @param array<string,mixed> $filters
     * @param array{limit?:int,offset?:int,order_sql?:string} $opts
     * @return array{total:int,items:list<array<string,mixed>>}
     */
    public static function list(array $filters, array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['total' => 0, 'items' => []];
        }
        [$where, $params] = self::where($filters);
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT COUNT(*) FROM base_security_events' . $where);
        $st->execute($params);
        $total = (int)$st->fetchColumn();

        $order = (string)($opts['order_sql'] ?? 'created_at DESC');
        $order = preg_match('/^[a-z_]+ (ASC|DESC)$/i', $order) ? $order : 'created_at DESC';
        $sql = 'SELECT id, created_at, type, severity, user_id, ip, subject, data_json
                FROM base_security_events' . $where . ' ORDER BY ' . $order . ', id DESC';
        $limit = max(0, (int)($opts['limit'] ?? 50));
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . max(0, (int)($opts['offset'] ?? 0));
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = [];
        foreach ($st->fetchAll() ?: [] as $r) {
            $data = null;
            if (is_string($r['data_json'] ?? null) && $r['data_json'] !== '') {
                $dec = json_decode($r['data_json'], true);
                $data = is_array($dec) ? $dec : null;
            }
            $items[] = [
                'id' => (int)$r['id'],
                'created_at' => (string)$r['created_at'],
                'type' => (string)$r['type'],
                'severity' => (string)$r['severity'],
                'user_id' => (int)$r['user_id'],
                'ip' => (string)$r['ip'],
                'subject' => (string)$r['subject'],
                'data' => $data,
            ];
        }

        return ['total' => $total, 'items' => $items];
    }

    /**
     * Counts per type and severity for a window (default: last 7 days).
     *
     * @return list<array{type:string,severity:string,n:int,last_at:string}>
     */
    public static function summary(int $days = 7): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $days = max(1, min(365, $days));
        $st = Database::pdo()->prepare(
            'SELECT type, severity, COUNT(*) AS n, MAX(created_at) AS last_at
             FROM base_security_events
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)
             GROUP BY type, severity ORDER BY n DESC LIMIT 100'
        );
        $st->execute();
        $out = [];
        foreach ($st->fetchAll() ?: [] as $r) {
            $out[] = ['type' => (string)$r['type'], 'severity' => (string)$r['severity'], 'n' => (int)$r['n'], 'last_at' => (string)$r['last_at']];
        }

        return $out;
    }

    /**
     * Distinct staff ids and types present in the dataset (date window only) for filter selectors.
     *
     * @param array<string,mixed> $filters
     * @return array{user_ids:list<int>,types:list<string>}
     */
    public static function filterValues(array $filters): array
    {
        if (!self::tableReady()) {
            return ['user_ids' => [], 'types' => []];
        }
        [$where, $params] = self::where([
            'date_from' => $filters['date_from'] ?? '',
            'date_to' => $filters['date_to'] ?? '',
        ]);
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT DISTINCT user_id FROM base_security_events' . $where . ' LIMIT 500');
        $st->execute($params);
        $users = array_values(array_filter(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []), static fn (int $u): bool => $u > 0));
        $st = $pdo->prepare('SELECT DISTINCT type FROM base_security_events' . $where . ' ORDER BY type LIMIT 200');
        $st->execute($params);
        $types = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);

        return ['user_ids' => $users, 'types' => $types];
    }

    /** Delete rows older than the retention window. Returns the number of removed rows. */
    public static function purge(?int $days = null): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        $days = $days ?? self::retentionDays();
        $total = 0;
        $pdo = Database::pdo();
        // Bounded batches keep locks short on large journals.
        for ($i = 0; $i < 20; $i++) {
            $st = $pdo->prepare('DELETE FROM base_security_events WHERE created_at < DATE_SUB(NOW(), INTERVAL ' . max(1, $days) . ' DAY) LIMIT 5000');
            $st->execute();
            $n = $st->rowCount();
            $total += $n;
            if ($n < 5000) {
                break;
            }
        }

        return $total;
    }

    private static function cut(string $s, int $max): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
    }
}
