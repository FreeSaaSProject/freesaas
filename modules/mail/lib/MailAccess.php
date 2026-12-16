<?php
declare(strict_types=1);

/**
 * ACL helpers: shared mailbox (EMPLOYEE_ID=0) + own AI card vs manager/mail.manage.
 * Soft AI link via EventBus mail.owner.for_user — no hard dep on ai_employees.
 */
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
     * Non-manager IMAP/list visibility: always shared (0) + own AI card when linked.
     * Managers do not use this — they see all rows.
     *
     * @return list<int>
     */
    public static function visibleEmployeeIds(): array
    {
        $ids = [0];
        $own = self::currentEmployeeId();
        if ($own > 0) {
            $ids[] = $own;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Scope for list queries: managers see all; staff see shared + own AI.
     *
     * @return array{manager:bool,employee_ids:list<int>,user_id:int}
     */
    public static function listScope(): array
    {
        if (self::isManager()) {
            return ['manager' => true, 'employee_ids' => [], 'user_id' => (int)Auth::userId()];
        }

        return [
            'manager' => false,
            'employee_ids' => self::visibleEmployeeIds(),
            'user_id' => (int)Auth::userId(),
        ];
    }

    /** Employee-scoped row (inbox/drafts): managers always; staff: shared(0) or own AI. */
    public static function canAccessEmployeeRow(int $employeeIdOnRow): bool
    {
        if (self::isManager()) {
            return true;
        }

        return in_array(max(0, $employeeIdOnRow), self::visibleEmployeeIds(), true);
    }

    /**
     * Scope filter for bulk DELETE/UPDATE on messages.
     * null = no extra filter (manager); otherwise EMPLOYEE_ID IN (...).
     *
     * @return list<int>|null
     */
    public static function bulkEmployeeIds(): ?array
    {
        if (self::isManager()) {
            return null;
        }

        return self::visibleEmployeeIds();
    }

    /**
     * Draft row ACL: manager; or author (USER_ID); or AI-owned draft for own card.
     *
     * @param array<string,mixed> $row
     */
    public static function canAccessDraftRow(array $row): bool
    {
        if (self::isManager()) {
            return true;
        }
        if ((int)($row['USER_ID'] ?? 0) === (int)Auth::userId()) {
            return true;
        }
        $eid = (int)($row['EMPLOYEE_ID'] ?? 0);

        return $eid > 0 && self::canAccessEmployeeRow($eid);
    }
}
