<?php
declare(strict_types=1);

/** Shared UI helpers: section tabs, filter option lists, subject normalize. */
final class MailUi
{
    public static function canViewSends(): bool
    {
        return Auth::can('mail.view')
            || Auth::can('mail.draft')
            || Auth::can('mail.manage')
            || Auth::capability('SUPERADMIN_ACCESS');
    }

    /** @return 'dialogs'|'inbox'|'drafts'|'sends'|'settings'|'' */
    public static function currentTab(): string
    {
        $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        if (str_starts_with($path, '/mail/settings')) {
            return 'settings';
        }
        if (str_starts_with($path, '/mail/dialogs')) {
            return 'dialogs';
        }
        if (str_starts_with($path, '/mail/inbox')) {
            return 'inbox';
        }
        if (str_starts_with($path, '/mail/drafts')) {
            return 'drafts';
        }
        if (str_starts_with($path, '/mail/sends')) {
            return 'sends';
        }
        return '';
    }

    /**
     * @return list<array{id:int,label:string}>
     */
    public static function accountOptions(?int $employeeScope = null): array
    {
        $out = [];
        foreach (MailAccountsRepository::list() as $row) {
            $eid = (int)($row['EMPLOYEE_ID'] ?? 0);
            if ($employeeScope !== null && $employeeScope > 0 && $eid !== $employeeScope && $eid !== 0) {
                continue;
            }
            $name = trim((string)($row['NAME'] ?? ''));
            $email = trim((string)($row['FROM_EMAIL'] ?? $row['IMAP_USER'] ?? ''));
            $label = $name !== '' ? $name : $email;
            if ($name !== '' && $email !== '' && stripos($name, $email) === false) {
                $label .= ' · ' . $email;
            }
            $out[] = ['id' => (int)$row['ID'], 'label' => $label !== '' ? $label : ('#' . (int)$row['ID'])];
        }
        return $out;
    }

    /**
     * Owner options for filters / account binding (EventBus mail.account.owner_options).
     *
     * @return list<array{id:int,label:string}>
     */
    public static function employeeOptions(): array
    {
        if (!class_exists('EventBus', false)) {
            return [];
        }
        $payload = EventBus::emit('mail.account.owner_options', ['options' => []]);
        $list = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        $out = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int)($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $label = trim((string)($row['label'] ?? ''));
            $out[] = ['id' => $id, 'label' => $label !== '' ? $label : ('#' . $id)];
        }
        return $out;
    }

    /** @return array<int,string> */
    public static function employeeNamesById(): array
    {
        $map = [];
        foreach (self::employeeOptions() as $opt) {
            $map[(int)$opt['id']] = (string)$opt['label'];
        }
        return $map;
    }

    /** @return array<int,string> */
    public static function accountNamesById(): array
    {
        $map = [];
        foreach (self::accountOptions() as $opt) {
            $map[(int)$opt['id']] = (string)$opt['label'];
        }
        return $map;
    }

    public static function normalizeSubject(string $subject): string
    {
        $s = trim($subject);
        $prev = null;
        while ($s !== $prev) {
            $prev = $s;
            $s = preg_replace('/^(re|fw|fwd|sv|aw|ответ|пересл)\s*:\s*/iu', '', $s) ?? $s;
            $s = trim($s);
        }
        return mb_strtolower($s);
    }
}
