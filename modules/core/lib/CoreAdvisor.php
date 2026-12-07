<?php
declare(strict_types=1);

/**
 * Advisor provider for the platform itself (EventBus advisor.collect / advisor.deep_steps):
 * agent token, cron, unfinished module setup, recommended modules that are off, base URL / HTTPS,
 * SUPERADMIN count, risky agent flags, host environment. Product modules report their own items.
 */
final class CoreAdvisor
{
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
        foreach ([
            'agentToken', 'cron', 'setupUnfinished', 'maturity', 'baseUrl', 'superadmins',
            'agentDelete', 'demoReadonly', 'environment', 'recommendedOff',
        ] as $check) {
            try {
                foreach (self::$check() as $it) {
                    $items[] = $it;
                }
            } catch (Throwable $e) {
                error_log('[core advisor] ' . $check . ': ' . $e->getMessage());
            }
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
            'id' => 'core.catalog',
            'label' => t('core.advisor.step_catalog'),
            'run' => [self::class, 'catalogStep'],
        ];
        return $payload;
    }

    /** New modules published in the catalog (remote fetch → deep step only). @return list<array<string,mixed>> */
    public static function catalogStep(): array
    {
        if (!UpdateEngine::coreSourceFilled()) {
            return [];
        }
        $new = UpdateEngine::availableToInstall(true);
        $names = [];
        foreach ($new as $row) {
            $names[] = (string)($row['id'] ?? '');
        }
        $names = array_values(array_filter($names, static fn(string $s): bool => $s !== ''));
        if ($names === []) {
            return [];
        }
        return [[
            'id' => 'core.new_modules',
            'owner' => 'core',
            'severity' => 'info',
            'title' => t('core.advisor.new_modules.title', ['n' => (string)count($names)]),
            'detail' => implode(', ', array_slice($names, 0, 12)) . (count($names) > 12 ? '…' : ''),
            'why' => t('core.advisor.new_modules.why'),
            'risk' => t('core.advisor.new_modules.risk'),
            'href' => '/modules',
            'capability' => 'SUPERADMIN_ACCESS',
        ]];
    }

    /** @return list<array<string,mixed>> */
    private static function agentToken(): array
    {
        if (!class_exists('AgentAuth', false)) {
            return [];
        }
        if (AgentAuth::isConfigured()) {
            return [[
                'id' => 'core.agent_token_ok',
                'owner' => 'core',
                'severity' => 'ok',
                'title' => t('core.advisor.agent_token_ok.title'),
                'href' => '/settings',
            ]];
        }
        return [[
            'id' => 'core.agent_token',
            'owner' => 'core',
            'severity' => 'warn',
            'title' => t('core.advisor.agent_token.title'),
            'detail' => t('core.advisor.agent_token.detail'),
            'why' => t('core.advisor.agent_token.why'),
            'risk' => t('core.advisor.agent_token.risk'),
            'href' => '/settings',
            'capability' => 'SUPERADMIN_ACCESS',
        ]];
    }

    /** @return list<array<string,mixed>> */
    private static function cron(): array
    {
        if (!class_exists('Cron', false) || !Cron::tablesReady()) {
            return [];
        }
        $hint = Cron::staleHint();
        if ($hint === null) {
            return [[
                'id' => 'core.cron_ok',
                'owner' => 'core',
                'severity' => 'ok',
                'title' => t('core.advisor.cron_ok.title'),
                'href' => '/cron',
            ]];
        }
        return [[
            'id' => 'core.cron_stale',
            'owner' => 'core',
            'severity' => 'warn',
            'title' => t('core.advisor.cron_stale.title'),
            'detail' => $hint,
            'why' => t('core.advisor.cron_stale.why'),
            'risk' => t('core.advisor.cron_stale.risk'),
            'href' => '/cron',
        ]];
    }

    /** @return list<array<string,mixed>> */
    private static function setupUnfinished(): array
    {
        $names = [];
        foreach (ModuleManager::all() as $id => $meta) {
            if (empty($meta['_enabled']) || $id === 'core') {
                continue;
            }
            $steps = ModulesActivate::declaredSetupSteps((string)$id);
            if ($steps === []) {
                continue;
            }
            $progress = ModulesActivate::setupProgress((string)$id);
            $closed = array_flip(array_merge($progress['done'], $progress['skipped']));
            foreach ($steps as $step) {
                if (!isset($closed[(string)$step['id']])) {
                    $names[] = (string)$id;
                    break;
                }
            }
        }
        if ($names === []) {
            return [];
        }
        return [[
            'id' => 'core.setup_unfinished',
            'owner' => 'core',
            'severity' => 'info',
            'title' => t('core.advisor.setup_unfinished.title', ['n' => (string)count($names)]),
            'detail' => implode(', ', array_slice($names, 0, 15)) . (count($names) > 15 ? '…' : ''),
            'why' => t('core.advisor.setup_unfinished.why'),
            'risk' => t('core.advisor.setup_unfinished.risk'),
            'href' => '/modules/' . rawurlencode($names[0]) . '/activate',
            'capability' => 'SUPERADMIN_ACCESS',
        ]];
    }

    /** @return list<array<string,mixed>> */
    private static function maturity(): array
    {
        $names = [];
        foreach (ModuleManager::all() as $id => $meta) {
            if (empty($meta['_enabled'])) {
                continue;
            }
            $m = ModuleCatalog::maturityOf((string)$id);
            if ($m === 'alpha' || $m === 'beta') {
                $names[] = $id . ' (' . $m . ')';
            }
        }
        if ($names === []) {
            return [];
        }
        return [[
            'id' => 'core.maturity',
            'owner' => 'core',
            'severity' => 'info',
            'title' => t('core.advisor.maturity.title', ['n' => (string)count($names)]),
            'detail' => implode(', ', array_slice($names, 0, 15)) . (count($names) > 15 ? '…' : ''),
            'why' => t('core.advisor.maturity.why'),
            'risk' => t('core.advisor.maturity.risk'),
            'href' => '/modules',
        ]];
    }

    /** @return list<array<string,mixed>> */
    private static function baseUrl(): array
    {
        $out = [];
        $base = rtrim(trim((string)Config::get('app', 'base_url', '')), '/');
        if ($base === '') {
            $out[] = [
                'id' => 'core.base_url',
                'owner' => 'core',
                'severity' => 'warn',
                'title' => t('core.advisor.base_url.title'),
                'detail' => t('core.advisor.base_url.detail'),
                'why' => t('core.advisor.base_url.why'),
                'risk' => t('core.advisor.base_url.risk'),
                'href' => '/settings',
                'capability' => 'SUPERADMIN_ACCESS',
            ];
        } elseif (stripos($base, 'http://') === 0) {
            $host = (string)parse_url($base, PHP_URL_HOST);
            $local = $host === 'localhost' || $host === '127.0.0.1' || $host === '::1'
                || substr($host, -6) === '.local' || substr($host, -5) === '.test';
            if (!$local) {
                $out[] = [
                    'id' => 'core.no_https',
                    'owner' => 'core',
                    'severity' => 'warn',
                    'title' => t('core.advisor.no_https.title'),
                    'detail' => t('core.advisor.no_https.detail'),
                    'why' => t('core.advisor.no_https.why'),
                    'risk' => t('core.advisor.no_https.risk'),
                    'href' => '/settings',
                    'capability' => 'SUPERADMIN_ACCESS',
                ];
            }
        }
        if (strtoupper(trim((string)Config::get('app', 'timezone', 'UTC'))) === 'UTC') {
            $out[] = [
                'id' => 'core.timezone',
                'owner' => 'core',
                'severity' => 'info',
                'title' => t('core.advisor.timezone.title'),
                'detail' => t('core.advisor.timezone.detail'),
                'why' => t('core.advisor.timezone.why'),
                'risk' => t('core.advisor.timezone.risk'),
                'href' => '/settings',
                'capability' => 'SUPERADMIN_ACCESS',
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private static function superadmins(): array
    {
        if (!Database::tableExists('base_users') || !Database::tableExists('base_admin_statuses')
            || !Database::columnExists('base_admin_statuses', 'SUPERADMIN_ACCESS')) {
            return [];
        }
        $st = Database::pdo()->query(
            "SELECT COUNT(*) FROM base_users u
             WHERE u.enabled = '1' AND (
               u.ID_STATUS IN (SELECT ID FROM base_admin_statuses WHERE SUPERADMIN_ACCESS > 0)
               OR u.ID_STATUS2 IN (SELECT ID FROM base_admin_statuses WHERE SUPERADMIN_ACCESS > 0)
             )"
        );
        $n = $st ? (int)$st->fetchColumn() : 0;
        if ($n <= 1) {
            return [];
        }
        return [[
            'id' => 'core.superadmins',
            'owner' => 'core',
            'severity' => 'warn',
            'title' => t('core.advisor.superadmins.title', ['n' => (string)$n]),
            'detail' => t('core.advisor.superadmins.detail'),
            'why' => t('core.advisor.superadmins.why'),
            'risk' => t('core.advisor.superadmins.risk'),
            'href' => '/users',
            'capability' => 'SUPERADMIN_ACCESS',
        ]];
    }

    /** @return list<array<string,mixed>> */
    private static function agentDelete(): array
    {
        if (!class_exists('AgentHttp', false) || !AgentHttp::allowsDelete()) {
            return [];
        }
        return [[
            'id' => 'core.agent_delete',
            'owner' => 'core',
            'severity' => 'warn',
            'title' => t('core.advisor.agent_delete.title'),
            'detail' => t('core.advisor.agent_delete.detail'),
            'why' => t('core.advisor.agent_delete.why'),
            'risk' => t('core.advisor.agent_delete.risk'),
            'href' => '/settings',
            'capability' => 'SUPERADMIN_ACCESS',
        ]];
    }

    /** @return list<array<string,mixed>> */
    private static function demoReadonly(): array
    {
        $raw = strtolower(trim((string)Config::get('app', 'demo_readonly', '0')));
        if (!in_array($raw, ['1', 'true', 'yes', 'on'], true)) {
            return [];
        }
        return [[
            'id' => 'core.demo_readonly',
            'owner' => 'core',
            'severity' => 'warn',
            'title' => t('core.advisor.demo_readonly.title'),
            'detail' => t('core.advisor.demo_readonly.detail'),
            'why' => t('core.advisor.demo_readonly.why'),
            'risk' => t('core.advisor.demo_readonly.risk'),
            'href' => '/settings',
            'capability' => 'SUPERADMIN_ACCESS',
        ]];
    }

    /** @return list<array<string,mixed>> */
    private static function environment(): array
    {
        $out = [];
        if (PHP_VERSION_ID < 80200) {
            $out[] = [
                'id' => 'core.php_old',
                'owner' => 'core',
                'severity' => 'info',
                'title' => t('core.advisor.php_old.title', ['v' => PHP_VERSION]),
                'detail' => t('core.advisor.php_old.detail'),
                'why' => t('core.advisor.php_old.why'),
                'risk' => t('core.advisor.php_old.risk'),
                'capability' => 'SUPERADMIN_ACCESS',
            ];
        }
        $dir = base_path('');
        $free = @disk_free_space($dir);
        $total = @disk_total_space($dir);
        if (is_float($free) && is_float($total) && $total > 0) {
            $pct = (int)floor($free / $total * 100);
            if ($free < 1024 * 1024 * 1024 || $pct < 5) {
                $out[] = [
                    'id' => 'core.disk_low',
                    'owner' => 'core',
                    'severity' => 'warn',
                    'title' => t('core.advisor.disk_low.title', ['free' => (string)round($free / 1048576) . ' MB', 'pct' => (string)$pct]),
                    'detail' => t('core.advisor.disk_low.detail'),
                    'why' => t('core.advisor.disk_low.why'),
                    'risk' => t('core.advisor.disk_low.risk'),
                    'href' => '/disk',
                    'capability' => 'SUPERADMIN_ACCESS',
                ];
            }
        }
        return $out;
    }

    /** Modules flagged recommended (or whose recommend_when is met) that are still off and can be enabled. @return list<array<string,mixed>> */
    private static function recommendedOff(): array
    {
        $out = [];
        foreach (ModuleManager::all() as $id => $meta) {
            if (!is_array($meta) || !empty($meta['_enabled'])) {
                continue;
            }
            $rec = ModuleCatalog::recommendation($meta);
            if (!$rec['active']) {
                continue;
            }
            try {
                $st = ModuleManager::status((string)$id);
            } catch (Throwable $e) {
                continue;
            }
            if (empty($st['can_enable'])) {
                continue;
            }
            $name = t((string)($meta['name'] ?? (string)$id));
            $out[] = [
                'id' => 'core.recommend:' . $id,
                'owner' => 'core',
                'severity' => 'info',
                'title' => t('core.advisor.recommend.title', ['module' => $name]),
                'detail' => $rec['reason'],
                'why' => t('core.advisor.recommend.why'),
                'risk' => t('core.advisor.recommend.risk', ['module' => $name]),
                'href' => '/modules/' . rawurlencode((string)$id) . '/activate',
                'capability' => 'SUPERADMIN_ACCESS',
            ];
        }
        return $out;
    }
}
