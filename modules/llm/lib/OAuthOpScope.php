<?php
declare(strict_types=1);

/**
 * What an OAuth/MCP bearer may do with product tools, beyond the user's own permissions.
 *
 * An external agent inherits every right of the staff user who clicked Allow, including the
 * `SUPERADMIN_ACCESS` bypass. These keys narrow the tool catalog for OAuth/MCP calls only
 * (the in-app assistant and the staff UI are unaffected):
 * - `[llm] oauth_superadmin_ops` = allow (default, legacy) | deny — hide ops gated by SUPERADMIN_ACCESS
 *   (module install, roles, settings, backups, …);
 * - `oauth_deny_classes` — data classes (personal, health, biometric, financial, secret): modules that
 *   declare such data in `module.json` → `data` are hidden (module `core` is exempt: it declares
 *   password columns for the whole platform; use `oauth_deny_ops` for core tools);
 * - `oauth_deny_modules` — module ids; `oauth_deny_ops` — op ids or prefixes ending in `.`.
 *
 * Enforced by two generic assistant hooks, so list and call share one decision.
 */
final class OAuthOpScope
{
    public const CLASSES = ['personal', 'health', 'biometric', 'financial', 'secret'];

    /** @return list<string> */
    private static function list(string $key): array
    {
        $out = [];
        foreach (explode(',', (string)Config::get('llm', $key, '')) as $v) {
            $v = strtolower(trim($v));
            if ($v !== '') {
                $out[] = $v;
            }
        }

        return array_values(array_unique($out));
    }

    public static function superadminDenied(): bool
    {
        return strtolower(trim((string)Config::get('llm', 'oauth_superadmin_ops', 'allow'))) === 'deny';
    }

    /** @return list<string> */
    public static function denyClasses(): array
    {
        return array_values(array_intersect(self::list('oauth_deny_classes'), self::CLASSES));
    }

    /** @return list<string> */
    public static function denyModules(): array
    {
        return self::list('oauth_deny_modules');
    }

    /** @return list<string> */
    public static function denyOps(): array
    {
        return self::list('oauth_deny_ops');
    }

    public static function restricted(): bool
    {
        return self::superadminDenied() || self::denyClasses() !== [] || self::denyModules() !== [] || self::denyOps() !== [];
    }

    /**
     * Data classes a module declares in `module.json` → `data` (tables and keys).
     *
     * @return list<string>
     */
    public static function moduleClasses(string $moduleId): array
    {
        $m = ModuleManager::get($moduleId);
        $data = is_array($m['data'] ?? null) ? $m['data'] : [];
        $found = [];
        foreach ((array)($data['tables'] ?? []) as $cols) {
            foreach ((array)$cols as $class) {
                $found[(string)$class] = true;
            }
        }
        foreach ((array)($data['keys'] ?? []) as $class) {
            $found[(string)$class] = true;
        }

        return array_values(array_intersect(self::CLASSES, array_keys($found)));
    }

    /**
     * Why an op is closed to OAuth/MCP callers, '' when it is open.
     *
     * @param array<string,mixed> $op catalog row (id, module, capability)
     */
    public static function denyReason(array $op): string
    {
        $id = strtolower((string)($op['id'] ?? ''));
        $module = strtolower((string)($op['module'] ?? ''));
        if (self::superadminDenied() && trim((string)($op['capability'] ?? '')) === 'SUPERADMIN_ACCESS') {
            return 'superadmin_op';
        }
        foreach (self::denyOps() as $d) {
            if ($d === $id || (substr($d, -1) === '.' && strncmp($id, $d, strlen($d)) === 0)) {
                return 'op_denied';
            }
        }
        if ($module !== '' && in_array($module, self::denyModules(), true)) {
            return 'module_denied';
        }
        $classes = self::denyClasses();
        if ($classes !== [] && $module !== '' && $module !== 'core' && array_intersect($classes, self::moduleClasses($module)) !== []) {
            return 'class_denied';
        }

        return '';
    }

    /** Only calls that arrived with an OAuth bearer are narrowed. */
    private static function active(): bool
    {
        return class_exists('BearerAuth', false) && BearerAuth::current() !== null && self::restricted();
    }

    public static function onCatalog($payload)
    {
        if (!is_array($payload) || !is_array($payload['ops'] ?? null) || !self::active()) {
            return $payload;
        }
        $payload['ops'] = array_values(array_filter(
            $payload['ops'],
            static fn ($op): bool => !is_array($op) || self::denyReason($op) === ''
        ));

        return $payload;
    }

    public static function onGuard($payload)
    {
        if (!is_array($payload) || !is_array($payload['op'] ?? null) || !self::active()) {
            return $payload;
        }
        $reason = self::denyReason($payload['op']);
        if ($reason === '') {
            return $payload;
        }
        $ctx = BearerAuth::current() ?? [];
        $payload['allow'] = false;
        $payload['error'] = 'Tool not available to external agents: ' . (string)($payload['op']['id'] ?? '');
        EventBus::emit('llm.oauth.tool_denied', [
            'op_id' => (string)($payload['op']['id'] ?? ''),
            'module' => (string)($payload['op']['module'] ?? ''),
            'reason' => $reason,
            'client_id' => (string)($ctx['client_id'] ?? ''),
            'user_id' => (int)($ctx['user_id'] ?? 0),
        ]);

        return $payload;
    }

    /**
     * Counts for the settings page: tools hidden from external agents vs all assistant tools
     * (evaluated for a bearer, ignoring the current user's own rights).
     *
     * @return array{total:int,hidden:int,by_reason:array<string,int>}
     */
    public static function preview(): array
    {
        $total = 0;
        $hidden = 0;
        $by = [];
        foreach (AgentHttp::allOps() as $op) {
            if (empty($op['assistant']) || !isset(ModuleManager::routes()[(string)($op['path'] ?? '')])) {
                continue;
            }
            $total++;
            $r = self::denyReason($op);
            if ($r !== '') {
                $hidden++;
                $by[$r] = ($by[$r] ?? 0) + 1;
            }
        }

        return ['total' => $total, 'hidden' => $hidden, 'by_reason' => $by];
    }

    /**
     * Persist the policy (ids are normalised; unknown classes are dropped).
     *
     * @param list<string> $classes
     * @param list<string> $modules
     * @param list<string> $ops
     */
    public static function save(bool $denySuperadmin, array $classes, array $modules, array $ops, string $refreshReuse): void
    {
        $norm = static function (array $v, ?array $allowed = null, string $re = '/^[a-z0-9_.]+$/'): string {
            $out = [];
            foreach ($v as $x) {
                $x = strtolower(trim((string)$x));
                if ($x === '' || !preg_match($re, $x) || ($allowed !== null && !in_array($x, $allowed, true))) {
                    continue;
                }
                $out[$x] = true;
            }

            return implode(',', array_keys($out));
        };
        Config::set('llm', 'oauth_superadmin_ops', $denySuperadmin ? 'deny' : 'allow');
        Config::set('llm', 'oauth_deny_classes', $norm($classes, self::CLASSES));
        Config::set('llm', 'oauth_deny_modules', $norm($modules));
        Config::set('llm', 'oauth_deny_ops', $norm($ops));
        $refreshReuse = in_array($refreshReuse, ['off', 'log', 'revoke'], true) ? $refreshReuse : 'log';
        Config::set('llm', 'oauth_refresh_reuse', $refreshReuse);
    }
}
