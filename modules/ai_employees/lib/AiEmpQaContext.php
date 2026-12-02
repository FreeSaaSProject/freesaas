<?php
declare(strict_types=1);

/**
 * Request-scoped QA sandbox flag. When active, side effects that would leave the
 * isolated contour (bot/mail outbound, long-term memory, real booking) are refused.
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
