<?php
declare(strict_types=1);

/** ACL helpers: employee-scoped drafts/inbox vs manager/mail.manage. */
final class MailAccess
{
    public static function isManager(): bool
    {
        return Auth::can('mail.manage') || Auth::capability('SUPERADMIN_ACCESS');
    }

    /** Linked digital employee id for the current user, or 0. */
    public static function currentEmployeeId(): int
    {
        if (!class_exists('AiEmpEmployees', false)) {
            return 0;
        }
        $uid = (int)Auth::userId();
        if ($uid < 1) {
            return 0;
        }
        $emp = AiEmpEmployees::findByUserId($uid);
        return $emp !== null ? (int)$emp['ID'] : 0;
    }

    public static function canDraft(): bool
    {
        return Auth::can('mail.draft') || Auth::can('mail.manage') || Auth::capability('SUPERADMIN_ACCESS');
    }

    public static function canInbox(): bool
    {
        return Auth::can('mail.inbox') || Auth::can('mail.view') || Auth::can('mail.manage')
            || Auth::capability('SUPERADMIN_ACCESS');
    }

    /**
     * Scope for list queries: managers see all (employee_id unset); employees see own.
     *
     * @return array{employee_id?:int,manager:bool}
     */
    public static function listScope(): array
    {
        if (self::isManager()) {
            return ['manager' => true];
        }
        $eid = self::currentEmployeeId();
        if ($eid < 1) {
            // Staff with mail.draft but no AI card: scope by user_id in pages.
            return ['manager' => false, 'employee_id' => 0];
        }
        return ['manager' => false, 'employee_id' => $eid];
    }

    /** Employee-scoped row (inbox/drafts): managers always; others only own EMPLOYEE_ID. */
    public static function canAccessEmployeeRow(int $employeeIdOnRow): bool
    {
        if (self::isManager()) {
            return true;
        }
        $scope = self::listScope();
        return $employeeIdOnRow === (int)($scope['employee_id'] ?? 0);
    }

    /** Scope filter for bulk DELETE/UPDATE: null = no extra filter (manager). */
    public static function bulkEmployeeScope(): ?int
    {
        if (self::isManager()) {
            return null;
        }
        return (int)(self::listScope()['employee_id'] ?? 0);
    }
}
