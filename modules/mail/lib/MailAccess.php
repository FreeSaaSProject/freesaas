<?php
declare(strict_types=1);

/** ACL helpers: employee-scoped drafts/inbox vs manager/mail.manage. */
final class MailAccess
{
    public static function isManager(): bool
    {
        return Auth::can('mail.manage') || Auth::capability('SUPERADMIN_ACCESS');
    }

    /**
     * Linked owner id for the current user (digital employee when AI is on), or 0.
     * Resolved via EventBus mail.owner.for_user — mail itself does not hard-depend on ai_employees.
     */
    public static function currentEmployeeId(): int
    {
        $uid = (int)Auth::userId();
        if ($uid < 1) {
            return 0;
        }
        if (!class_exists('EventBus', false)) {
            return 0;
        }
        $payload = EventBus::emit('mail.owner.for_user', [
            'user_id' => $uid,
            'owner_id' => 0,
        ]);
        return max(0, (int)($payload['owner_id'] ?? 0));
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
