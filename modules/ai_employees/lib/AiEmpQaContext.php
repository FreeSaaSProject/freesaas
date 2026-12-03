<?php
declare(strict_types=1);

/**
 * Request-scoped QA sandbox flag. When active, side effects that would leave the
 * isolated contour (bot/mail outbound, long-term memory, real booking/CRM) are
 * refused or dry-run. Attempts are persisted on the bound QA session META_JSON
 * for TOOL_LOG_JSON.isolation (blocked counters + dry_runs + tool_calls; secrets stay manager-only).
 *
 * Attribution is session/task-bound only (scoped runtime token or explicit enter).
 * Never falls back to "latest open QA session for employee".
 */
final class AiEmpQaContext
{
    private const DRY_RUN_CAP = 50;
    private const DEFERRED_CAP = 50;
    private const TOOL_CALL_CAP = 100;

    private static int $sessionId = 0;
    private static int $employeeId = 0;
    private static int $clientId = 0;
    private static int $taskId = 0;
    private static int $attemptId = 0;
    private static int $seriesId = 0;
    private static string $runtimeSessionId = '';

    /**
     * @param array{
     *   task_id?:int,
     *   attempt_id?:int,
     *   series_id?:int,
     *   runtime_session_id?:string
     * } $extra
     */
    public static function enter(int $sessionId, int $employeeId, int $clientId = 0, array $extra = []): void
    {
        self::$sessionId = max(0, $sessionId);
        self::$employeeId = max(0, $employeeId);
        self::$clientId = max(0, $clientId);
        self::$taskId = max(0, (int)($extra['task_id'] ?? self::$taskId));
        self::$attemptId = max(0, (int)($extra['attempt_id'] ?? self::$attemptId));
        self::$seriesId = max(0, (int)($extra['series_id'] ?? self::$seriesId));
        $rs = trim((string)($extra['runtime_session_id'] ?? self::$runtimeSessionId));
        self::$runtimeSessionId = mb_substr($rs, 0, 64, 'UTF-8');
    }

    /**
     * Bind from a bearer ctx that carries qa_* fields (scoped QA runtime token).
     *
     * @param array<string,mixed> $ctx
     */
    public static function bindFromBearer(array $ctx): void
    {
        $sessionId = (int)($ctx['qa_session_id'] ?? 0);
        $employeeId = (int)($ctx['employee_id'] ?? 0);
        if ($sessionId < 1 || $employeeId < 1) {
            return;
        }
        self::enter($sessionId, $employeeId, 0, [
            'task_id' => (int)($ctx['qa_task_id'] ?? 0),
            'attempt_id' => (int)($ctx['qa_attempt_id'] ?? 0),
            'series_id' => (int)($ctx['qa_series_id'] ?? 0),
            'runtime_session_id' => (string)($ctx['qa_runtime_session_id'] ?? ''),
        ]);
        if (self::$clientId < 1) {
            self::$clientId = self::clientIdForSession($sessionId);
        }
    }

    /**
     * Bind from a QA task lease PROGRESS_MD (claim/complete paths without scoped token).
     * Only when exactly this task maps to one session — never "latest open".
     */
    public static function bindFromTaskProgress(int $employeeId, int $taskId, string $progressMd, int $attemptId = 0): void
    {
        if ($employeeId < 1 || $taskId < 1) {
            return;
        }
        $sessionId = 0;
        $seriesId = 0;
        if (preg_match('/qa_session_id=(\d+)/', $progressMd, $m)) {
            $sessionId = (int)$m[1];
        }
        if (preg_match('/qa_series_id=(\d+)/', $progressMd, $m)) {
            $seriesId = (int)$m[1];
        }
        if ($sessionId < 1 && Database::tableExists('base_ai_emp_qa_messages')) {
            try {
                $st = Database::pdo()->prepare(
                    "SELECT SESSION_ID FROM base_ai_emp_qa_messages
                     WHERE TASK_ID = ? AND ROLE = 'client' ORDER BY ID DESC LIMIT 1"
                );
                $st->execute([$taskId]);
                $sessionId = (int)$st->fetchColumn();
            } catch (Throwable $e) {
                $sessionId = 0;
            }
        }
        if ($sessionId < 1) {
            return;
        }
        self::enter($sessionId, $employeeId, self::clientIdForSession($sessionId), [
            'task_id' => $taskId,
            'attempt_id' => $attemptId,
            'series_id' => $seriesId,
        ]);
    }

    public static function leave(): void
    {
        self::$sessionId = 0;
        self::$employeeId = 0;
        self::$clientId = 0;
        self::$taskId = 0;
        self::$attemptId = 0;
        self::$seriesId = 0;
        self::$runtimeSessionId = '';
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

    public static function taskId(): int
    {
        return self::$taskId;
    }

    public static function attemptId(): int
    {
        return self::$attemptId;
    }

    public static function seriesId(): int
    {
        return self::$seriesId;
    }

    /**
     * Record a refused side effect (bot_send, memory_write, booking, …)
     * into the bound QA session meta (survives across MCP requests).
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
     * @param array<string,mixed> $requestSafe
     */
    public static function noteDryRun(string $kind, array $result, array $requestSafe = []): void
    {
        $k = self::kindKey($kind);
        $entry = [
            'kind' => $k,
            'at' => time(),
            'task_id' => self::$taskId,
            'attempt_id' => self::$attemptId,
            'series_id' => self::$seriesId,
            'call_id' => self::newCallId(),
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
        self::noteToolCall($k, $requestSafe, $result, [
            'dry_run' => true,
            'ok' => !empty($result['ok']) || !isset($result['ok']),
            'call_id' => (string)$entry['call_id'],
        ]);
    }

    /**
     * Server-authoritative tool telemetry (independent of model tool_log / tasks.complete).
     *
     * @param array<string,mixed> $requestSafe
     * @param array<string,mixed> $result
     * @param array{dry_run?:bool,ok?:bool,blocked?:bool,call_id?:string,error?:string,duration_ms?:int,deferred_id?:string} $opts
     */
    public static function noteToolCall(string $name, array $requestSafe, array $result = [], array $opts = []): void
    {
        $k = self::kindKey($name);
        if ($k === '' || $k === 'other') {
            return;
        }
        $now = time();
        $callId = trim((string)($opts['call_id'] ?? ''));
        if ($callId === '') {
            $callId = self::newCallId();
        }
        $entry = [
            'name' => $k,
            'call_id' => $callId,
            'task_id' => self::$taskId,
            'attempt_id' => self::$attemptId,
            'series_id' => self::$seriesId,
            'session_id' => self::$sessionId,
            'runtime_session_id' => self::$runtimeSessionId,
            'started_at' => $now,
            'finished_at' => $now,
            'duration_ms' => max(0, (int)($opts['duration_ms'] ?? 0)),
            'dry_run' => !empty($opts['dry_run']),
            'blocked' => !empty($opts['blocked']),
            'ok' => array_key_exists('ok', $opts) ? (bool)$opts['ok'] : true,
            'error' => mb_substr(trim((string)($opts['error'] ?? '')), 0, 240, 'UTF-8'),
            'deferred_id' => mb_substr(trim((string)($opts['deferred_id'] ?? '')), 0, 64, 'UTF-8'),
            'request' => self::boundedResult(self::scrubSensitive($requestSafe)),
            'result' => self::boundedResult(self::scrubSensitive($result)),
        ];
        self::mutateMeta(static function (array &$meta) use ($entry): void {
            $iso =& self::isolationRef($meta);
            if (!isset($iso['tool_calls']) || !is_array($iso['tool_calls'])) {
                $iso['tool_calls'] = [];
            }
            $iso['tool_calls'][] = $entry;
            if (count($iso['tool_calls']) > self::TOOL_CALL_CAP) {
                $iso['tool_calls'] = array_slice($iso['tool_calls'], -self::TOOL_CALL_CAP);
            }
            $iso['updated_at'] = time();
        });
    }

    /**
     * Schedule a follow-up intent that must not enter production queues.
     * Idempotent on kind + due_at + summary + payload (or explicit idempotency_key).
     *
     * @param array{due_at:int,summary?:string,kind?:string,payload?:array<string,mixed>,idempotency_key?:string} $intent
     * @return string deferred entry id (empty when skipped / unbound)
     */
    public static function noteDeferred(array $intent): string
    {
        $due = max(0, (int)($intent['due_at'] ?? 0));
        if ($due < 1) {
            return '';
        }
        $kind = self::kindKey((string)($intent['kind'] ?? 'deferred'));
        $summary = mb_substr(trim((string)($intent['summary'] ?? '')), 0, 500, 'UTF-8');
        $payload = is_array($intent['payload'] ?? null)
            ? self::boundedResult($intent['payload'])
            : [];
        $explicit = trim((string)($intent['idempotency_key'] ?? ''));
        $idem = $explicit !== ''
            ? mb_substr($explicit, 0, 128, 'UTF-8')
            : hash('sha256', $kind . '|' . $due . '|' . $summary . '|' . json_encode($payload, JSON_UNESCAPED_UNICODE));
        $deferredId = '';
        self::mutateMeta(static function (array &$meta) use ($kind, $due, $summary, $payload, $idem, &$deferredId): void {
            $iso =& self::isolationRef($meta);
            if (!isset($iso['deferred']) || !is_array($iso['deferred'])) {
                $iso['deferred'] = [];
            }
            foreach ($iso['deferred'] as $row) {
                if (!is_array($row) || !empty($row['fired'])) {
                    continue;
                }
                if ((string)($row['idempotency_key'] ?? '') === $idem) {
                    $deferredId = (string)($row['id'] ?? '');
                    return;
                }
            }
            $deferredId = 'd_' . substr($idem, 0, 16);
            $iso['deferred'][] = [
                'id' => $deferredId,
                'kind' => $kind,
                'due_at' => $due,
                'summary' => $summary,
                'payload' => $payload,
                'idempotency_key' => $idem,
                'task_id' => self::$taskId,
                'attempt_id' => self::$attemptId,
                'at' => time(),
                'fired' => false,
            ];
            if (count($iso['deferred']) > self::DEFERRED_CAP) {
                $iso['deferred'] = array_slice($iso['deferred'], -self::DEFERRED_CAP);
            }
            $iso['updated_at'] = time();
        });
        return $deferredId;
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
        $sid = self::resolveBoundSessionId();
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

    /**
     * True when this request is bound to a QA session (scoped token or enter()).
     * Production tokens are never blocked by a sibling QA lease (no mutual influence).
     */
    public static function blocksSideEffects(?int $employeeId = null): bool
    {
        if (self::active()) {
            return true;
        }
        if (class_exists(AiEmpBearer::class, false) && AiEmpBearer::currentQaSessionId() > 0) {
            return true;
        }
        unset($employeeId);
        return false;
    }

    private static function kindKey(string $kind): string
    {
        return preg_replace('/[^a-z0-9_]+/i', '_', strtolower(trim($kind))) ?: 'other';
    }

    private static function newCallId(): string
    {
        try {
            return bin2hex(random_bytes(8));
        } catch (Throwable $e) {
            return uniqid('qa', true);
        }
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function scrubSensitive(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $key = strtolower((string)$k);
            if (preg_match('/(password|secret|token|authorization|api_key|verify_code|code|otp)/', $key)) {
                $out[$k] = '[redacted]';
                continue;
            }
            if (is_array($v)) {
                $out[$k] = self::scrubSensitive($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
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
        $sid = $sessionId > 0 ? $sessionId : self::resolveBoundSessionId();
        if ($sid < 1 || !Database::tableExists('base_ai_emp_qa_sessions')) {
            // Unbound: never attribute to another session (no latest-open fallback).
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

    /**
     * Only the explicitly bound session — never "latest open for employee".
     */
    private static function resolveBoundSessionId(): int
    {
        if (self::$sessionId > 0) {
            return self::$sessionId;
        }
        if (class_exists(AiEmpBearer::class, false)) {
            $sid = AiEmpBearer::currentQaSessionId();
            if ($sid > 0) {
                return $sid;
            }
        }
        return 0;
    }

    private static function clientIdForSession(int $sessionId): int
    {
        if ($sessionId < 1 || !Database::tableExists('base_ai_emp_qa_sessions')) {
            return 0;
        }
        try {
            $st = Database::pdo()->prepare('SELECT CLIENT_ID FROM base_ai_emp_qa_sessions WHERE ID = ? LIMIT 1');
            $st->execute([$sessionId]);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}
