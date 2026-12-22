<?php
declare(strict_types=1);

/** Advisor + layout notice: the pseudonymized data mode is an instance-wide state that must never be forgotten. */
final class ImportAdvisor
{
    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function collect($payload)
    {
        if (!is_array($payload) || !ImportDataMode::isPseudonymized()) {
            return $payload;
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        try {
            $items[] = [
                'id' => 'import.pseudo_mode_on',
                'owner' => 'import',
                'severity' => 'warn',
                'title' => t('import.advisor.on.title'),
                'detail' => t('import.advisor.on.detail'),
                'why' => t('import.advisor.on.why'),
                'risk' => t('import.advisor.on.risk'),
                'href' => '/import/settings',
            ];
            if (!Secrets::enabled() || !Config::isSealed(ImportDataMode::INI_SECTION, 'pseudo_secret')) {
                $items[] = [
                    'id' => 'import.pseudo_key_plain',
                    'owner' => 'import',
                    'severity' => 'warn',
                    'title' => t('import.advisor.key_plain.title'),
                    'detail' => t('import.advisor.key_plain.detail'),
                    'why' => t('import.advisor.key_plain.why'),
                    'risk' => t('import.advisor.key_plain.risk'),
                    'href' => '/import/settings',
                ];
            }
            $blocked = ImportDataMode::blockedWritesByModule(7);
            if ($blocked !== []) {
                $parts = [];
                foreach (array_slice($blocked, 0, 5, true) as $module => $n) {
                    $parts[] = $module . ' (' . $n . ')';
                }
                $items[] = [
                    'id' => 'import.pseudo_blocked_writes',
                    'owner' => 'import',
                    'severity' => 'warn',
                    'title' => t('import.advisor.blocked.title', ['n' => (string)array_sum($blocked)]),
                    'detail' => t('import.advisor.blocked.detail', ['modules' => implode(', ', $parts)]),
                    'why' => t('import.advisor.blocked.why'),
                    'risk' => t('import.advisor.blocked.risk'),
                    'href' => '/modules',
                ];
            }
        } catch (Throwable $e) {
            error_log('[import advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }

    /**
     * @param mixed $notices
     * @return mixed
     */
    public static function notices($notices)
    {
        if (!is_array($notices)) {
            $notices = [];
        }
        try {
            if (!ImportDataMode::isPseudonymized() || !Auth::check() || !Auth::can('import.view')) {
                return $notices;
            }
            $notices[] = [
                'id' => 'import.pseudo_mode',
                'tone' => 'warn',
                'href' => '/import/settings',
                'title' => t('import.notice.title'),
                'short' => t('import.notice.short'),
            ];
        } catch (Throwable $e) {
            // ignore
        }
        return $notices;
    }
}
