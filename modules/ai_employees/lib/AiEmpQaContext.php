<?php
declare(strict_types=1);

/**
 * Request-scoped QA sandbox flag. When active, side effects that would leave the
 * isolated contour (bot/mail outbound, long-term memory, real booking/CRM) are
 * refused or dry-run. Attempts are persisted on the open QA session META_JSON
 * for TOOL_LOG_JSON.isolation (blocked counters + dry_runs; secrets stay manager-only).
 */
final class AiEmpQaContext
{
    private const DRY_RUN_CAP = 50;
    private const DEFERRED_CAP = 50;

    private static int $sessionId = 0;
    private static int $employeeId = 0;
    private static int $clientId = 0;

    public static function enter(int $sessionId, int $employeeId, int $clientId = 0): void
    {
        self::$sessionId = max(0, $sessionId);
        self::$employeeId = max(0, $employeeId);
        self::$clientId = max(0, $clientId);
    }

    public static function leave(): void
    {
        self::$sessionId = 0;
        self::$employeeId = 0;
        self::$clientId = 0;
    }

    public static function active(): bool
    {
        return self::$sessionId > 0;
    }

    public static function sessionId(): int
    {
        return self::$sessionId;
    }

    public static function employeeId(): int
    {
        return self::$employeeId;
    }

    public static function clientId(): int
    {
        return self::$clientId;
    }

    /**
     * Record a refused side effect (bot_send, memory_write, booking, …)
     * into the open QA session meta (survives across MCP requests).
     */
    public static function noteBlocked(string $kind): void
    {
        $k = self::kindKey($kind);
        self::mutateMeta(static function (array &$meta) use ($k): void {
            $iso =& self::isolationRef($meta);
            if (!isset($iso['blocked']) || !is_array($iso['blocked'])) {
                $iso['blocked'] = [];
            }
            $iso['blocked'][$k] = (int)($iso['blocked'][$k] ?? 0) + 1;
            $iso['updated_at'] = time();
        });
    }

    /**
     * Record a simulated write (booking/mail/CRM/…) with the payload returned to the agent.
     * Do not put manager-only secrets into $result — use setSecret().
     *
     * @param array<string,mixed> $result
     */
    public static function noteDryRun(string $kind, array $result): void
    {
        $k = self::kindKey($kind);
        $entry = [
            'kind' => $k,
            'at' => time(),
            'result' => self::boundedResult($result),
        ];
        self::mutateMeta(static function (array &$meta) use ($entry): void {
            $iso =& self::isolationRef($meta);
            if (!isset($iso['dry_runs']) || !is_array($iso['dry_runs'])) {
                $iso['dry_runs'] = [];
            }
            $iso['dry_runs'][] = $entry;
            if (count($iso['dry_runs']) > self::DRY_RUN_CAP) {
                $iso['dry_runs'] = array_slice($iso['dry_runs'], -self::DRY_RUN_CAP);
            }
            $iso['updated_at'] = time();
        });
    }

    /**
     * Schedule a follow-up intent that must not enter production queues.
     *
     * @param array{due_at:int,summary?:string,kind?:string,payload?:array<string,mixed>} $intent
     */
    public static function noteDeferred(array $intent): void
    {
        $due = max(0, (int)($intent['due_at'] ?? 0));
        if ($due < 1) {
            return;
        }
        $entry = [
            'kind' => self::kindKey((string)($intent['kind'] ?? 'deferred')),
            'due_at' => $due,
            'summary' => mb_substr(trim((string)($intent['summary'] ?? '')), 0, 500, 'UTF-8'),
            'payload' => is_array($intent['payload'] ?? null)
                ? self::boundedResult($intent['payload'])
                : [],
            'at' => time(),
            'fired' => false,
        ];
        self::mutateMeta(static function (array &$meta) use ($entry): void {
            $iso =& self::isolationRef($meta);
            if (!isset($iso['deferred']) || !is_array($iso['deferred'])) {
                $iso['deferred'] = [];
            }
            $iso['deferred'][] = $entry;
            if (count($iso['deferred']) > self::DEFERRED_CAP) {
                $iso['deferred'] = array_slice($iso['deferred'], -self::DEFERRED_CAP);
            }
            $iso['updated_at'] = time();
        });
    }

    /** Manager-only secret (e.g. email verify code). Never put into TOOL_LOG_JSON.isolation. */
    public static function setSecret(string $key, string $value): void
    {
        $k = self::kindKey($key);
        $v = mb_substr(trim($value), 0, 256, 'UTF-8');
        if ($k === '' || $v === '') {
            return;
        }
        self::mutateMeta(static function (array &$meta) use ($k, $v): void {
            if (!isset($meta['secrets']) || !is_array($meta['secrets'])) {
                $meta['secrets'] = [];
            }
            $meta['secrets'][$k] = $v;
            $meta['secrets_updated_at'] = time();
        });
    }

    public static function getSecret(string $key): string
    {
        $k = self::kindKey($key);
        $sid = self::resolveOpenSessionId();
        if ($sid < 1 || $k === '') {
            return '';
        }
        $meta = self::rawMeta($sid);
        $secrets = is_array($meta['secrets'] ?? null) ? $meta['secrets'] : [];
        return isset($secrets[$k]) ? (string)$secrets[$k] : '';
    }

    /** @return array<string,string> */
    public static function peekSecrets(int $sessionId): array
    {
        $meta = self::rawMeta($sessionId);
        $secrets = is_array($meta['secrets'] ?? null) ? $meta['secrets'] : [];
        $out = [];
        foreach ($secrets as $k => $v) {
            if (is_string($k) && (is_string($v) || is_numeric($v))) {
                $out[$k] = (string)$v;
            }
        }
        return $out;
    }

    /**
     * Isolation slice for TOOL_LOG (no secrets).
     *
     * @return array<string,mixed>
     */
    public static function isolationMeta(int $sessionId): array
    {
        $iso = self::rawMeta($sessionId)['isolation'] ?? [];
        if (!is_array($iso)) {
            return [];
        }
        unset($iso['secrets']);
        return $iso;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function deferredIntents(int $sessionId): array
    {
        $iso = self::isolationMeta($sessionId);
        $list = is_array($iso['deferred'] ?? null) ? $iso['deferred'] : [];
        $out = [];
        foreach ($list as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * Mark deferred intents as fired (by index list). Returns the rows that were marked.
     *
     * @param list<int>|null $indexes null = all unfired
     * @return list<array<string,mixed>>
     */
    public static function markDeferredFired(int $sessionId, ?array $indexes = null): array
    {
        $fired = [];
        self::mutateMeta(static function (array &$meta) use ($indexes, &$fired): void {
            $iso =& self::isolationRef($meta);
            if (!isset($iso['deferred']) || !is_array($iso['deferred'])) {
                return;
            }
            $want = $indexes === null ? null : array_fill_keys(array_map('intval', $indexes), true);
            foreach ($iso['deferred'] as $i => &$row) {
                if (!is_array($row) || !empty($row['fired'])) {
                    continue;
                }
                if ($want !== null && !isset($want[(int)$i])) {
                    continue;
                }
                $row['fired'] = true;
                $row['fired_at'] = time();
                $fired[] = $row;
            }
            unset($row);
            $iso['updated_at'] = time();
        }, $sessionId);
        return $fired;
    }

    /** True during an in-request QA session or while the employee holds an open QA lease. */
    public static function blocksSideEffects(?int $employeeId = null): bool
    {
        if (self::active()) {
            return true;
        }
        $eid = $employeeId ?? 0;
        if ($eid < 1 && class_exists(AiEmpBearer::class, false)) {
            $eid = AiEmpBearer::currentEmployeeId();
        }
        if ($eid < 1 || !Database::tableExists('base_ai_emp_task_leases')) {
            return false;
        }
        try {
            $st = Database::pdo()->prepare(
                "SELECT 1 FROM base_ai_emp_task_leases
                 WHERE EMPLOYEE_ID = ? AND SOURCE = 'qa_sandbox'
                   AND EXEC_STATUS IN ('pending','running','deferred','waiting_event','waiting_approval')
                 LIMIT 1"
            );
            $st->execute([$eid]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function kindKey(string $kind): string
    {
        return preg_replace('/[^a-z0-9_]+/i', '_', strtolower(trim($kind))) ?: 'other';
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private static function boundedResult(array $result): array
    {
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return ['ok' => true];
        }
        if (strlen($json) <= 8000) {
            return $result;
        }
        return ['truncated' => true, 'preview' => substr($json, 0, 2000)];
    }

    /** @return array<string,mixed> */
    private static function rawMeta(int $sessionId): array
    {
        if ($sessionId < 1 || !Database::tableExists('base_ai_emp_qa_sessions')) {
            return [];
        }
        try {
            $st = Database::pdo()->prepare('SELECT META_JSON FROM base_ai_emp_qa_sessions WHERE ID = ? LIMIT 1');
            $st->execute([$sessionId]);
            $raw = (string)$st->fetchColumn();
            $meta = $raw !== '' ? json_decode($raw, true) : [];
            return is_array($meta) ? $meta : [];
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * @param callable(array<string,mixed>):void $fn
     */
    private static function mutateMeta(callable $fn, int $sessionId = 0): void
    {
        $sid = $sessionId > 0 ? $sessionId : self::resolveOpenSessionId();
        if ($sid < 1 || !Database::tableExists('base_ai_emp_qa_sessions')) {
            return;
        }
        try {
            $pdo = Database::pdo();
            $st = $pdo->prepare('SELECT META_JSON FROM base_ai_emp_qa_sessions WHERE ID = ? LIMIT 1');
            $st->execute([$sid]);
            $raw = (string)$st->fetchColumn();
            $meta = $raw !== '' ? json_decode($raw, true) : [];
            if (!is_array($meta)) {
                $meta = [];
            }
            $fn($meta);
            $pdo->prepare('UPDATE base_ai_emp_qa_sessions SET META_JSON = ? WHERE ID = ?')
                ->execute([json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $sid]);
        } catch (Throwable $e) {
            // never break the caller path
        }
    }

    /**
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    private static function &isolationRef(array &$meta): array
    {
        if (!isset($meta['isolation']) || !is_array($meta['isolation'])) {
            $meta['isolation'] = [];
        }
        return $meta['isolation'];
    }

    private static function resolveOpenSessionId(): int
    {
        if (self::$sessionId > 0) {
            return self::$sessionId;
        }
        $eid = self::$employeeId;
        if ($eid < 1 && class_exists(AiEmpBearer::class, false)) {
            $eid = AiEmpBearer::currentEmployeeId();
        }
        if ($eid < 1 || !Database::tableExists('base_ai_emp_qa_sessions')) {
            return 0;
        }
        try {
            $st = Database::pdo()->prepare(
                "SELECT ID FROM base_ai_emp_qa_sessions WHERE EMPLOYEE_ID = ? AND STATUS = 'open' ORDER BY ID DESC LIMIT 1"
            );
            $st->execute([$eid]);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}
