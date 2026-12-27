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

    /**
     * Whole outbound journal. Legacy (default): everyone who can open the page (view / draft / manage /
     * director) reads it all. `[mail] sends_scope_strict=1`: draft-only staff see only their own sends.
     */
    public static function canViewAllSends(): bool
    {
        if ((string)Config::get('mail', 'sends_scope_strict', '0') !== '1') {
            return self::canViewSends();
        }

        return Auth::can('mail.view')
            || Auth::can('mail.manage')
            || Auth::capability('SUPERADMIN_ACCESS');
    }

    /** Delete / requeue outbound rows (changes what the system sends): managers only. */
    public static function canManageSends(): bool
    {
        return Auth::can('mail.manage') || Auth::capability('SUPERADMIN_ACCESS');
    }

    /** Operator filter for the sends journal: 0 = no filter, >0 = only rows queued by this user. */
    public static function sendsOperatorScope(): int
    {
        return self::canViewAllSends() ? 0 : (int)Auth::userId();
    }

    /** @param array<string,mixed> $row base_mail_sends row */
    public static function canAccessSendRow(array $row): bool
    {
        $scope = self::sendsOperatorScope();

        return $scope === 0 || (int)($row['ID_OPERATOR'] ?? 0) === $scope;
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
     * @param list<int>|null $employeeIds null = all accounts; otherwise EMPLOYEE_ID IN ids (incl. 0 = shared)
     * @return list<array{id:int,label:string}>
     */
    public static function accountOptionsForViewer(?array $employeeIds = null): array
    {
        $allow = null;
        if ($employeeIds !== null) {
            $allow = array_values(array_unique(array_map('intval', $employeeIds)));
        }
        $out = [];
        foreach (MailAccountsRepository::list() as $row) {
            $eid = (int)($row['EMPLOYEE_ID'] ?? 0);
            if ($allow !== null && !in_array($eid, $allow, true)) {
                continue;
            }
            $name = trim((string)($row['NAME'] ?? ''));
            $email = trim((string)($row['FROM_EMAIL'] ?? $row['IMAP_USER'] ?? ''));
            $label = $name !== '' ? $name : $email;
            if ($name !== '' && $email !== '' && stripos($name, $email) === false) {
                $label .= ' · ' . $email;
            }
            if ($eid === 0) {
                $shared = t('mail.filter.shared');
                if ($label === '' || $label === ('#' . (int)$row['ID'])) {
                    $label = $shared;
                } elseif (stripos($label, $shared) === false) {
                    $label .= ' · ' . $shared;
                }
            }
            $out[] = ['id' => (int)$row['ID'], 'label' => $label !== '' ? $label : ('#' . (int)$row['ID'])];
        }
        return $out;
    }

    /**
     * @return list<array{id:int,label:string}>
     */
    public static function accountOptions(?int $employeeScope = null): array
    {
        if ($employeeScope === null) {
            return self::accountOptionsForViewer(null);
        }
        if ($employeeScope > 0) {
            return self::accountOptionsForViewer([0, $employeeScope]);
        }

        return self::accountOptionsForViewer([0]);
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
            $s = preg_replace('/^' . I18n::wordsRe('mail.words.reply') . '\s*[:：]\s*/iu', '', $s) ?? $s;
            $s = trim($s);
        }
        return mb_strtolower($s);
    }
}
