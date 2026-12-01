<?php
declare(strict_types=1);

/**
 * Advisor provider (EventBus advisor.collect / advisor.deep_steps): the updates module reports
 * its own state. The default repo lives in UpdateConfig; the advisor only sees the item + action.
 */
final class UpdatesAdvisor
{
    public const STALE_DAYS = 14;

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function collect($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        try {
            foreach (self::items() as $it) {
                $items[] = $it;
            }
        } catch (Throwable $e) {
            error_log('[updates advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function deepSteps($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $payload['steps'] = is_array($payload['steps'] ?? null) ? $payload['steps'] : [];
        $payload['steps'][] = [
            'id' => 'updates.remote',
            'label' => t('updates.advisor.step_remote'),
            'run' => [self::class, 'remoteStep'],
        ];
        return $payload;
    }

    /** Remote check of the core package only (1-2 requests); refreshes the cached state. @return list<array> */
    public static function remoteStep(): array
    {
        if (!UpdateEngine::coreSourceFilled()) {
            return [];
        }
        UpdateEngine::check('core');
        return [];
    }

    /** @return list<array<string,mixed>> */
    private static function items(): array
    {
        $out = [];
        $canAct = !Auth::check() || (Auth::can('updates.apply') && Auth::capability('SUPERADMIN_ACCESS'));

        if (!UpdateEngine::coreSourceFilled()) {
            $repo = UpdateEngine::defaultCoreRepo();
            $item = [
                'id' => 'updates.repo_missing',
                'owner' => 'updates',
                'severity' => 'warn',
                'title' => t('updates.advisor.repo_missing.title'),
                'detail' => t('updates.advisor.repo_missing.detail', ['repo' => $repo]),
                'why' => t('updates.advisor.repo_missing.why'),
                'risk' => t('updates.advisor.repo_missing.risk'),
                'href' => '/updates/settings',
            ];
            if ($canAct) {
                $item['action'] = [
                    'path' => '/updates/settings',
                    'label' => t('updates.advisor.fill_label', ['repo' => $repo]),
                    'confirm' => t('updates.advisor.fill_confirm', ['repo' => $repo]),
                    'fields' => ['action' => 'fill_default'],
                ];
            }
            $out[] = $item;
            return $out;
        }

        $core = UpdateEngine::coreSettings();
        $repoLabel = trim((string)($core['repo'] ?? '')) !== ''
            ? (string)$core['repo'] . '@' . (string)($core['channel'] ?? 'main')
            : t('updates.advisor.custom_source');
        $out[] = [
            'id' => 'updates.repo_ok',
            'owner' => 'updates',
            'severity' => 'ok',
            'title' => t('updates.advisor.repo_ok.title', ['repo' => $repoLabel]),
            'detail' => t('updates.advisor.repo_ok.detail'),
            'href' => '/updates/settings',
        ];

        $st = UpdateEngine::status();
        $n = (int)($st['available_count'] ?? 0);
        if ($n > 0) {
            $out[] = [
                'id' => 'updates.available',
                'owner' => 'updates',
                'severity' => 'info',
                'title' => t('updates.advisor.available.title', ['n' => (string)$n]),
                'detail' => t('updates.advisor.available.detail'),
                'why' => t('updates.advisor.available.why'),
                'risk' => t('updates.advisor.available.risk'),
                'href' => '/updates',
            ];
        }

        $last = isset($st['last_check']) ? strtotime((string)$st['last_check']) : false;
        $ageDays = $last !== false ? (int)floor((time() - (int)$last) / 86400) : -1;
        if ($last === false || $ageDays >= self::STALE_DAYS) {
            $out[] = [
                'id' => 'updates.stale_check',
                'owner' => 'updates',
                'severity' => 'info',
                'title' => $last === false
                    ? t('updates.advisor.stale.title_never')
                    : t('updates.advisor.stale.title', ['days' => (string)$ageDays]),
                'detail' => t('updates.advisor.stale.detail'),
                'why' => t('updates.advisor.stale.why'),
                'risk' => t('updates.advisor.stale.risk'),
                'href' => '/updates',
            ];
        }

        $conflicts = count(UpdateEngine::conflicts());
        if ($conflicts > 0) {
            $out[] = [
                'id' => 'updates.conflicts',
                'owner' => 'updates',
                'severity' => 'warn',
                'title' => t('updates.advisor.conflicts.title', ['n' => (string)$conflicts]),
                'detail' => t('updates.advisor.conflicts.detail'),
                'why' => t('updates.advisor.conflicts.why'),
                'risk' => t('updates.advisor.conflicts.risk'),
                'href' => '/updates',
            ];
        }

        $frozen = UpdateEngine::frozenModules();
        if ($frozen !== []) {
            $out[] = [
                'id' => 'updates.frozen',
                'owner' => 'updates',
                'severity' => 'info',
                'title' => t('updates.advisor.frozen.title', ['n' => (string)count($frozen)]),
                'detail' => implode(', ', $frozen),
                'why' => t('updates.advisor.frozen.why'),
                'risk' => t('updates.advisor.frozen.risk'),
                'href' => '/updates/settings',
            ];
        }

        // Backups on + migrations run without a DB dump: suggest the dump (soft link to backups by module id only).
        if (ModuleManager::isEnabled('backups') && empty($core['db_backup_before_migrate'])) {
            $out[] = [
                'id' => 'updates.db_backup',
                'owner' => 'updates',
                'severity' => 'info',
                'title' => t('updates.advisor.db_backup.title'),
                'detail' => t('updates.advisor.db_backup.detail'),
                'why' => t('updates.advisor.db_backup.why'),
                'risk' => t('updates.advisor.db_backup.risk'),
                'href' => '/updates/settings',
            ];
        }

        foreach (UpdateEngine::externalSources() as $src) {
            if (!empty($src['token_set'])) {
                continue;
            }
            $pkg = (string)($src['package'] ?? $src['id'] ?? '');
            if ($pkg === '') {
                continue;
            }
            $out[] = [
                'id' => 'updates.source_token:' . $pkg,
                'owner' => 'updates',
                'severity' => 'info',
                'title' => t('updates.advisor.source_token.title', ['pkg' => $pkg]),
                'detail' => t('updates.advisor.source_token.detail'),
                'why' => t('updates.advisor.source_token.why'),
                'risk' => t('updates.advisor.source_token.risk'),
                'href' => '/updates/settings',
            ];
        }
        return $out;
    }
}
