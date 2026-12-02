<?php
declare(strict_types=1);

/**
 * Request-scoped QA sandbox flag. When active, side effects that would leave the
 * isolated contour (bot/mail outbound, long-term memory, real booking) are refused.
 * Blocked attempts are persisted on the open QA session META_JSON for TOOL_LOG_JSON.
 */
final class AiEmpQaContext
{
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
        $k = preg_replace('/[^a-z0-9_]+/i', '_', strtolower(trim($kind))) ?: 'other';
        $sid = self::resolveOpenSessionId();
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
            if (!isset($meta['isolation']) || !is_array($meta['isolation'])) {
                $meta['isolation'] = [];
            }
            if (!isset($meta['isolation']['blocked']) || !is_array($meta['isolation']['blocked'])) {
                $meta['isolation']['blocked'] = [];
            }
            $meta['isolation']['blocked'][$k] = (int)($meta['isolation']['blocked'][$k] ?? 0) + 1;
            $meta['isolation']['updated_at'] = time();
            $pdo->prepare('UPDATE base_ai_emp_qa_sessions SET META_JSON = ? WHERE ID = ?')
                ->execute([json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $sid]);
        } catch (Throwable $e) {
            // never break the caller path
        }
    }

    /** @return array<string,mixed> */
    public static function isolationMeta(int $sessionId): array
    {
        if ($sessionId < 1 || !Database::tableExists('base_ai_emp_qa_sessions')) {
            return [];
        }
        try {
            $st = Database::pdo()->prepare('SELECT META_JSON FROM base_ai_emp_qa_sessions WHERE ID = ? LIMIT 1');
            $st->execute([$sessionId]);
            $raw = (string)$st->fetchColumn();
            $meta = $raw !== '' ? json_decode($raw, true) : [];
            return is_array($meta['isolation'] ?? null) ? $meta['isolation'] : [];
        } catch (Throwable $e) {
            return [];
        }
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
}
