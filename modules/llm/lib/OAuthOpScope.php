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
 *
 * The same four keys with the prefix `model_` (`model_superadmin_ops`, `model_deny_classes`, `model_deny_modules`,
 * `model_deny_ops`) narrow the in-app assistant while it talks to an EXTERNAL model; a local or trusted model
 * (see LlmConfig::isExternalUrl) keeps the full catalog. Nothing set = nothing hidden.
 *
 * `[llm] model_own_opt_in=1` lets each user open to external models the modules closed by a data class that hold only
 * the user's OWN records (`module.json` → `data.owner_only: true`, e.g. the wellness diary). Off for every user until
 * they turn it on themselves; modules with records about other people (medical cards) stay closed.
 */
final class OAuthOpScope
{
    public const SCOPES = ['oauth', 'model'];
    public const CLASSES = ['personal', 'health', 'biometric', 'financial', 'secret'];

    private const OWN_PREF = 'llm.model_own_data';

    public static function ownOptInAllowed(): bool
    {
        return (string)Config::get('llm', 'model_own_opt_in', '0') === '1';
    }

    /** The current user allowed external models to see their own records. */
    public static function ownAllowed(): bool
    {
        return self::ownOptInAllowed() && UserPrefsRepository::get(Auth::userId(), self::OWN_PREF) === '1';
    }

    public static function setOwnAllowed(bool $on): void
    {
        UserPrefsRepository::set(Auth::userId(), self::OWN_PREF, $on ? '1' : '0');
        EventBus::emit('llm.model_scope.own_changed', ['user_id' => Auth::userId(), 'on' => $on]);
    }

    /** Enabled modules this switch opens, by name. @return array<string,string> */
    public static function ownModules(): array
    {
        $out = [];
        foreach (ModuleManager::all() as $m) {
            $id = (string)$m['id'];
            if (ModuleManager::isEnabled($id) && !empty($m['data']['owner_only']) && !in_array($id, self::denyModules('model'), true) && array_intersect(self::denyClasses('model'), self::moduleClasses($id)) !== []) {
                $out[$id] = t((string)$m['name']);
            }
        }

        return $out;
    }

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

    public static function superadminDenied(string $scope = 'oauth'): bool
    {
        return strtolower(trim((string)Config::get('llm', $scope . '_superadmin_ops', 'allow'))) === 'deny';
    }

    /** @return list<string> */
    public static function denyClasses(string $scope = 'oauth'): array
    {
        return array_values(array_intersect(self::list($scope . '_deny_classes'), self::CLASSES));
    }

    /** @return list<string> */
    public static function denyModules(string $scope = 'oauth'): array
    {
        return self::list($scope . '_deny_modules');
    }

    /** @return list<string> */
    public static function denyOps(string $scope = 'oauth'): array
    {
        return self::list($scope . '_deny_ops');
    }

    public static function restricted(string $scope = 'oauth'): bool
    {
        return self::superadminDenied($scope) || self::denyClasses($scope) !== [] || self::denyModules($scope) !== [] || self::denyOps($scope) !== [];
    }

    /**
     * Data classes a module declares in `module.json` → `data` (tables, keys, and `classes` for the module as a whole).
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

        foreach ((array)($data['classes'] ?? []) as $class) {
            $found[(string)$class] = true;
        }

        return array_values(array_intersect(self::CLASSES, array_keys($found)));
    }

    /**
     * Why an op is closed in this scope, '' when it is open.
     *
     * @param array<string,mixed> $op catalog row (id, module, capability)
     */
    public static function denyReason(array $op, string $scope = 'oauth'): string
    {
        $id = strtolower((string)($op['id'] ?? ''));
        // A tool of a connected FreeSaaS is judged as the module of the same name here.
        $module = strtolower((string)($op['data_module'] ?? $op['module'] ?? ''));
        if (self::superadminDenied($scope) && trim((string)($op['capability'] ?? '')) === 'SUPERADMIN_ACCESS') {
            return 'superadmin_op';
        }
        foreach (self::denyOps($scope) as $d) {
            if ($d === $id || (substr($d, -1) === '.' && strncmp($id, $d, strlen($d)) === 0)) {
                return 'op_denied';
            }
        }
        if ($module !== '' && in_array($module, self::denyModules($scope), true)) {
            return 'module_denied';
        }
        $classes = self::denyClasses($scope);
        if ($classes !== [] && $module !== '' && $module !== 'core' && array_intersect($classes, self::moduleClasses($module)) !== []
            && !($scope === 'model' && !empty(ModuleManager::get($module)['data']['owner_only']) && self::ownAllowed())) {
            return 'class_denied';
        }

        return '';
    }

    /** The assistant is answering with an external model right now and data of this module is closed to it. */
    public static function closedInTurn(string $module): bool
    {
        $turn = class_exists('AssistantHarness', false) ? AssistantHarness::turn() : null;

        return $turn !== null && $module !== '' && self::restricted('model') && LlmConfig::isExternal($turn['profile'])
            && self::denyReason(['id' => $module . '.data', 'module' => $module], 'model') !== '';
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

    /** `assistant.tools.model` (ops, profile): tools offered to the model of this profile. */
    public static function onModelCatalog($payload)
    {
        if (!is_array($payload) || !is_array($payload['ops'] ?? null) || !self::restricted('model') || !LlmConfig::isExternal($payload['profile'] ?? null)) {
            return $payload;
        }
        $payload['ops'] = array_values(array_filter(
            $payload['ops'],
            static fn ($op): bool => !is_array($op) || self::denyReason($op, 'model') === ''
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
    public static function preview(string $scope = 'oauth'): array
    {
        $total = 0;
        $hidden = 0;
        $by = [];
        foreach (AgentHttp::allOps() as $op) {
            if (empty($op['assistant']) || !isset(ModuleManager::routes()[(string)($op['path'] ?? '')])) {
                continue;
            }
            $total++;
            $r = self::denyReason($op, $scope);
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
    public static function save(bool $denySuperadmin, array $classes, array $modules, array $ops, string $refreshReuse = '', string $scope = 'oauth'): void
    {
        if (!in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException('Unknown scope');
        }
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
        Config::set('llm', $scope . '_superadmin_ops', $denySuperadmin ? 'deny' : 'allow');
        Config::set('llm', $scope . '_deny_classes', $norm($classes, self::CLASSES));
        Config::set('llm', $scope . '_deny_modules', $norm($modules));
        Config::set('llm', $scope . '_deny_ops', $norm($ops));
        if ($scope !== 'oauth') {
            return;
        }
        $refreshReuse = in_array($refreshReuse, ['off', 'log', 'revoke'], true) ? $refreshReuse : 'log';
        Config::set('llm', 'oauth_refresh_reuse', $refreshReuse);
    }
}
