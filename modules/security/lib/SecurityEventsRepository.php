<?php
declare(strict_types=1);

/**
 * Journal of security events (`base_journal` stream `security`).
 * Facts only: who (staff id), when, from which IP, what happened and counts/ids — never content.
 */
final class SecurityEventsRepository
{
    public const DEFAULT_RETENTION_DAYS = 365;

    public static function tableReady(): bool
    {
        try {
            return Database::tableExists('base_journal') && Database::tableExists('base_journal_detail');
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
            $type = self::cut((string)($row['type'] ?? ''), 64);
            if ($type === '') {
                return false;
            }
            $ready = self::tableReady();
            $sev = (string)($row['severity'] ?? 'info');
            $sev = in_array($sev, ['info', 'warn', 'alert'], true) ? $sev : 'info';
            $data = is_array($row['data'] ?? null) ? self::clean($row['data'], 0) : [];
            $json = $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $subject = (string)($row['subject'] ?? '');
            if ($subject === '') {
                $subject = self::subjectFor($type, $data);
            }
            $userId = max(0, (int)($row['user_id'] ?? 0));
            $ip = self::cut((string)($row['ip'] ?? ''), 45);
            $subject = self::cut($subject, 190);
            $uid = '';
            // File copy first: a later restore of an older dump must not be the only surviving record.
            // Inside a transaction the row may roll back (checks do this); do not keep a file copy
            // that reconcile would then write back. A test may force the file with useDir().
            $inTx = false;
            try {
                $inTx = Database::pdo()->inTransaction();
            } catch (Throwable $e) {
                $inTx = false;
            }
            if (class_exists('SecurityAuditFile', false) && (!$inTx || SecurityAuditFile::dirOverridden())) {
                $uid = SecurityAuditFile::append([
                    'type' => $type,
                    'severity' => $sev,
                    'user_id' => $userId,
                    'ip' => $ip,
                    'subject' => $subject,
                    'data' => $data === [] ? null : $data,
                ]);
            }
            if (!$ready) {
                return $uid !== '';
            }
            JournalStore::insert([
                'stream' => 'security',
                'actor' => $userId > 0 ? 'human' : 'system',
                'user_id' => $userId,
                'type' => $type,
                'severity' => $sev,
                'ok' => 1,
                'uid' => $uid !== '' ? $uid : null,
            ], [
                'ip' => $ip,
                'subject' => $subject,
                'data_json' => is_string($json) ? $json : null,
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
        $stream = (string)($f['stream'] ?? 'security');
        $w = [];
        $p = [];
        if (in_array($stream, ['security', 'agent', 'activity'], true)) {
            $w[] = 'j.stream = ?';
            $p[] = $stream;
        }
        $actor = (string)($f['actor'] ?? '');
        if (in_array($actor, ['human', 'agent', 'agent_token', 'system'], true)) {
            $w[] = 'j.actor = ?';
            $p[] = $actor;
        }
        $from = self::normalizeYmd((string)($f['date_from'] ?? ''));
        $to = self::normalizeYmd((string)($f['date_to'] ?? ''));
        if ($from !== '') {
            $w[] = 'j.created_at >= ?';
            $p[] = $from . ' 00:00:00';
        }
        if ($to !== '') {
            $w[] = 'j.created_at <= ?';
            $p[] = $to . ' 23:59:59';
        }
        $sev = (string)($f['severity'] ?? '');
        if (in_array($sev, ['info', 'warn', 'alert'], true)) {
            $w[] = 'j.severity = ?';
            $p[] = $sev;
        }
        $type = trim((string)($f['type'] ?? ''));
        if ($type !== '') {
            // exact type, or a family prefix written as "auth." / "auth.*"
            $prefix = rtrim($type, '*');
            if (substr($prefix, -1) === '.') {
                $w[] = 'j.type LIKE ?';
                $p[] = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
            } else {
                $w[] = 'j.type = ?';
                $p[] = $type;
            }
        }
        if ((int)($f['user_id'] ?? 0) > 0) {
            $w[] = 'j.user_id = ?';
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
        $st = $pdo->prepare('SELECT COUNT(*) FROM base_journal j' . $where);
        $st->execute($params);
        $total = (int)$st->fetchColumn();

        $order = (string)($opts['order_sql'] ?? 'created_at DESC');
        $order = preg_match('/^[a-z_]+ (ASC|DESC)$/i', $order) ? $order : 'created_at DESC';
        $order = 'j.' . $order;
        $sql = 'SELECT j.id, j.created_at, j.type, j.severity, j.user_id, j.actor, j.stream, j.ok,
                       d.ip, d.subject, d.data_json, d.agent_label, d.op_id, d.method, d.path,
                       d.side_effect, d.error_code, d.meta_json, d.duration_ms,
                       d.target_id, d.op, d.entity_id, d.cnt, d.channel
                FROM base_journal j
                LEFT JOIN base_journal_detail d ON d.journal_id = j.id'
            . $where . ' ORDER BY ' . $order . ', j.id DESC';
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
            $meta = null;
            if (is_string($r['meta_json'] ?? null) && $r['meta_json'] !== '') {
                $dec = json_decode($r['meta_json'], true);
                $meta = is_array($dec) ? $dec : null;
            }
            $items[] = [
                'id' => (int)$r['id'],
                'created_at' => (string)$r['created_at'],
                'type' => (string)$r['type'],
                'severity' => (string)$r['severity'],
                'user_id' => (int)$r['user_id'],
                'actor' => (string)($r['actor'] ?? ''),
                'stream' => (string)($r['stream'] ?? 'security'),
                'ok' => (int)($r['ok'] ?? 1) === 1,
                'ip' => (string)($r['ip'] ?? ''),
                'subject' => (string)($r['subject'] ?? ''),
                'data' => $data,
                'agent_label' => (string)($r['agent_label'] ?? ''),
                'op_id' => (string)($r['op_id'] ?? ''),
                'method' => (string)($r['method'] ?? ''),
                'path' => (string)($r['path'] ?? ''),
                'side_effect' => (string)($r['side_effect'] ?? ''),
                'error_code' => (string)($r['error_code'] ?? ''),
                'meta' => $meta,
                'duration_ms' => (int)($r['duration_ms'] ?? 0),
                'target_id' => (int)($r['target_id'] ?? 0),
                'op' => (int)($r['op'] ?? 0),
                'entity_id' => (int)($r['entity_id'] ?? 0),
                'cnt' => (int)($r['cnt'] ?? 0),
                'channel' => (int)($r['channel'] ?? 0),
            ];
        }

        return ['total' => $total, 'items' => $items];
    }

    /**
     * Counts per type and severity for a window (default: last 7 days).
     *
     * @return list<array{type:string,severity:string,n:int,last_at:string}>
     */
    /**
     * Counts of security-stream types inside the same date window as the journal table.
     * Type, severity and staff filters of the table are not applied, so the summary stays a jump list.
     *
     * @param array<string,mixed>|int $filters date window, or a day count for older callers
     * @return list<array{type:string,severity:string,n:int,last_at:string}>
     */
    public static function summary($filters = []): array
    {
        if (!self::tableReady()) {
            return [];
        }
        if (is_int($filters)) {
            $days = max(1, min(365, $filters));
            $filters = [
                'date_from' => date('Y-m-d', strtotime('-' . ($days - 1) . ' days')),
                'date_to' => date('Y-m-d'),
            ];
        }
        if (!is_array($filters)) {
            $filters = [];
        }
        [$where, $params] = self::where([
            'stream' => 'security',
            'date_from' => $filters['date_from'] ?? '',
            'date_to' => $filters['date_to'] ?? '',
        ]);
        $st = Database::pdo()->prepare(
            'SELECT j.type, j.severity, COUNT(*) AS n, MAX(j.created_at) AS last_at
             FROM base_journal j' . $where . '
             GROUP BY j.type, j.severity ORDER BY n DESC LIMIT 100'
        );
        $st->execute($params);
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
            'stream' => $filters['stream'] ?? 'security',
        ]);
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT DISTINCT j.user_id FROM base_journal j' . $where . ' LIMIT 500');
        $st->execute($params);
        $users = array_values(array_filter(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []), static fn (int $u): bool => $u > 0));
        $st = $pdo->prepare('SELECT DISTINCT j.type FROM base_journal j' . $where . ' ORDER BY j.type LIMIT 200');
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

        return JournalStore::purgeStream('security', max(1, $days));
    }

    /**
     * Write back one audit-file record that the database no longer has. Does not append to the file.
     *
     * @param array<string,mixed> $rec
     */
    public static function insertRestored(array $rec): bool
    {
        try {
            if (!self::tableReady()) {
                return false;
            }
            $uid = (string)($rec['uid'] ?? '');
            $type = self::cut((string)($rec['type'] ?? ''), 64);
            if ($uid === '' || $type === '') {
                return false;
            }
            $exists = Database::pdo()->prepare('SELECT 1 FROM base_journal WHERE uid = ? LIMIT 1');
            $exists->execute([$uid]);
            if ($exists->fetchColumn() !== false) {
                return false;
            }
            $sev = (string)($rec['severity'] ?? 'info');
            $sev = in_array($sev, ['info', 'warn', 'alert'], true) ? $sev : 'info';
            $data = is_array($rec['data'] ?? null) ? $rec['data'] : null;
            $json = $data === null ? null : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $userId = max(0, (int)($rec['user_id'] ?? 0));
            $id = JournalStore::insert([
                'created_at' => (string)($rec['at'] ?? date('Y-m-d H:i:s')),
                'stream' => 'security',
                'actor' => $userId > 0 ? 'human' : 'system',
                'user_id' => $userId,
                'type' => $type,
                'severity' => $sev,
                'ok' => 1,
                'uid' => $uid,
            ], [
                'ip' => self::cut((string)($rec['ip'] ?? ''), 45),
                'subject' => self::cut((string)($rec['subject'] ?? ''), 190),
                'data_json' => is_string($json) ? $json : null,
            ]);

            return $id > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function cut(string $s, int $max): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
    }
}
