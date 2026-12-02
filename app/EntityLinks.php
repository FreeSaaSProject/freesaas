<?php
declare(strict_types=1);

/**
 * Relative + absolute admin URLs for known module entities (agents, bots, Activity).
 */
final class EntityLinks
{
    /**
     * Relative staff path or null when the entity is unknown / id invalid.
     */
    public static function path(string $module, string $entity, int $entityId): ?string
    {
        if ($entityId < 1) {
            return null;
        }
        $key = strtolower(trim($module)) . ':' . strtolower(trim($entity));
        switch ($key) {
            case 'clients:client':
                return '/clients/' . $entityId;
            case 'acquisition:call':
                return '/acquisition/calls/' . $entityId . '/edit';
            case 'acquisition:source':
                return '/acquisition/sources/' . $entityId . '/edit';
            case 'crm:deal':
                return '/crm/deals/' . $entityId;
            case 'crm:company':
                return '/crm/companies/' . $entityId;
            case 'calendar:event':
                return '/calendar/events/' . $entityId . '/edit';
            case 'orders:order':
                return '/orders/' . $entityId;
            case 'procedures:procedure':
                return '/procedures/' . $entityId . '/edit';
            case 'ledger:move':
                return '/ledger/moves/' . $entityId . '/edit';
            case 'ledger:account':
                return '/accounts/' . $entityId . '/edit';
            case 'docs:doc':
                return '/documents/' . $entityId . '/edit';
            case 'core:ticket':
            case 'core:news':
                return '/news/' . $entityId;
            case 'core:user':
                return '/users/' . $entityId;
            case 'ai_employees:employee':
            case 'ai_employees:card':
                return '/ai-employees/' . $entityId;
            case 'ai_employees:approval':
                return '/ai-employees/' . self::employeeIdForApproval($entityId) . '#approvals';
            case 'ai_employees:task':
                return self::taskCardPath($entityId);
            case 'mail:draft':
                return '/mail/drafts/' . $entityId;
            case 'mail:message':
                return '/mail/inbox/' . $entityId;
            case 'mail:send':
                return '/mail/sends?q=' . $entityId;
        }
        return null;
    }

    /** Absolute admin URL, or empty string when path unknown / admin base missing. */
    public static function adminUrl(string $module, string $entity, int $entityId): string
    {
        $path = self::path($module, $entity, $entityId);
        if ($path === null || $path === '') {
            return '';
        }
        return self::absolutize($path);
    }

    /** Turn a relative staff path into an absolute admin URL. */
    public static function absolutize(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        if (!class_exists('AppRuntime', false)) {
            return $path;
        }
        $abs = AppRuntime::adminUrl($path);
        return $abs !== '' ? $abs : $path;
    }

    /** @return array{open_url?:string,path?:string} */
    public static function openFields(string $module, string $entity, int $entityId): array
    {
        $path = self::path($module, $entity, $entityId);
        if ($path === null) {
            return [];
        }
        $out = ['path' => $path];
        $abs = self::absolutize($path);
        if ($abs !== '' && $abs !== $path) {
            $out['open_url'] = $abs;
        } elseif ($abs !== '') {
            $out['open_url'] = $abs;
        }
        return $out;
    }

    private static function employeeIdForApproval(int $approvalId): int
    {
        if ($approvalId < 1 || !class_exists('Database', false) || !Database::tableExists('base_ai_emp_approvals')) {
            return 0;
        }
        try {
            $st = Database::pdo()->prepare('SELECT EMPLOYEE_ID FROM base_ai_emp_approvals WHERE ID = ? LIMIT 1');
            $st->execute([$approvalId]);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    private static function taskCardPath(int $taskId): ?string
    {
        if ($taskId < 1 || !class_exists('Database', false) || !Database::tableExists('base_ai_emp_task_leases')) {
            return null;
        }
        try {
            $st = Database::pdo()->prepare('SELECT EMPLOYEE_ID FROM base_ai_emp_task_leases WHERE ID = ? LIMIT 1');
            $st->execute([$taskId]);
            $eid = (int)$st->fetchColumn();
            return $eid > 0 ? '/ai-employees/' . $eid : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}
