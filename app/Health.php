<?php
declare(strict_types=1);

/**
 * Platform + module health checks for agents and ops.
 *
 * Statuses: ok | degraded | fail | skipped
 * Aggregate: any fail → fail; else any degraded → degraded; else ok.
 */
final class Health
{
    /** @var list<array{id:string,module:string,fn:callable,label?:string}> */
    private static $checks = [];

    /** @var bool */
    private static $defaultsRegistered = false;

    /**
     * @param callable(): array{status:string,message?:string,error_code?:string,meta?:array} $fn
     */
    public static function register(string $id, string $module, callable $fn, string $label = ''): void
    {
        $id = trim($id);
        $module = trim($module);
        if ($id === '' || $module === '') {
            return;
        }
        self::$checks[] = [
            'id' => $id,
            'module' => $module,
            'fn' => $fn,
            'label' => $label,
        ];
    }

    /**
     * cfg/*.ini hold DB password, agent token, LLM/bot keys: flag files readable by any local user.
     *
     * @return array{status:string,message:string,meta?:array}
     */
    public static function secretFilesStatus(): array
    {
        $dir = dirname(Config::path());
        $files = array_merge(
            [Config::path(), $dir . '/updates.ini'],
            glob($dir . '/modules/*.ini') ?: []
        );
        $loose = [];
        foreach ($files as $f) {
            if (!is_file($f)) {
                continue;
            }
            $perms = @fileperms($f);
            if (is_int($perms) && ($perms & 0004) !== 0) {
                $loose[] = basename(dirname($f)) . '/' . basename($f);
            }
        }
        if ($loose === []) {
            return ['status' => 'ok', 'message' => 'config files are not world-readable'];
        }
        return [
            'status' => 'degraded',
            'message' => count($loose) . ' config file(s) readable by any local user (hold tokens/passwords)',
            'meta' => [
                'files' => array_slice($loose, 0, 20),
                'fixbook' => 'chmod 600 cfg/config.ini cfg/updates.ini cfg/modules/*.ini (web user must own them); '
                    . 'set app.secret_file_mode=0600 so new files are created tight',
            ],
        ];
    }

    /**
     * Sealed (enc:v1:) credentials need libsodium and the same cfg/secret.key (or FREESAAS_SECRET_KEY).
     * Sealing itself is opt-in, so "nothing sealed" is ok.
     *
     * @return array<string,mixed>
     */
    public static function secretsStatus(): array
    {
        $k = Secrets::keyStatus();
        $unreadable = Secrets::failures();
        $plain = 0;
        $sealed = 0;
        try {
            $inv = SecretsSweep::inventory();
            $plain = (int)$inv['ini']['plain'];
            $sealed = (int)$inv['ini']['sealed'];
            foreach ($inv['db'] as $ref => $row) {
                $plain += (int)$row['plain'];
                $sealed += (int)$row['sealed'];
                if ((int)$row['unreadable'] > 0) {
                    $unreadable[$ref] = 'unreadable_rows:' . (int)$row['unreadable'];
                }
            }
        } catch (Throwable $e) {
            // DB not reachable: platform.db reports that.
        }
        $meta = ['sealed' => $sealed, 'plain' => $plain, 'key' => $k['source'], 'key_id' => $k['id']];
        if ($unreadable !== []) {
            $meta['unreadable'] = array_slice(array_keys($unreadable), 0, 20);
            $meta['fixbook'] = 'Restore cfg/secret.key (or FREESAAS_SECRET_KEY) from the backup this data came with; '
                . 'values sealed with another key cannot be opened. Check: php bin/freesaas.php secrets status';
            return ['status' => 'fail', 'message' => count($unreadable) . ' sealed credential(s) cannot be opened', 'meta' => $meta];
        }
        if ($k['mode'] !== '' && (octdec($k['mode']) & 0077) !== 0) {
            $meta['fixbook'] = 'chmod 600 ' . $k['path'];
            return ['status' => 'degraded', 'message' => 'secret.key is readable by other local users', 'meta' => $meta];
        }
        if ($sealed > 0 && !$k['sodium']) {
            return ['status' => 'degraded', 'message' => 'sealed credentials present but libsodium is missing', 'meta' => $meta];
        }
        if ($sealed === 0) {
            $meta['fixbook'] = 'Optional: php bin/freesaas.php secrets seal --apply (back up cfg/ and the DB first)';
            return ['status' => 'ok', 'message' => $plain > 0 ? ($plain . ' stored credential(s) are not sealed (opt-in)') : 'no stored credentials to seal', 'meta' => $meta];
        }
        return ['status' => 'ok', 'message' => $sealed . ' credential(s) sealed' . ($plain > 0 ? ', ' . $plain . ' plain' : ''), 'meta' => $meta];
    }

    /** Update authenticity policy (`[updates] verify`): what is configured and whether it can work. */
    public static function updateTrustStatus(): array
    {
        $s = UpdateTrust::status();
        $meta = ['mode' => $s['mode'], 'sodium' => $s['sodium'], 'trusted_keys' => $s['trusted'], 'last_core_signed' => $s['last_core_signed']];
        if ($s['mode'] === 'off') {
            return ['status' => 'ok', 'message' => 'update signature check is off (instance choice)', 'meta' => $meta];
        }
        if ($s['mode'] === 'enforce' && !$s['sodium']) {
            $meta['fixbook'] = 'Enable the PHP sodium extension, or set verify=warn on /updates/settings (or POST /agent/update/trust)';
            return ['status' => 'fail', 'message' => 'verify=enforce but libsodium is missing: every update is refused', 'meta' => $meta];
        }
        if ($s['mode'] === 'enforce' && $s['trusted'] === 0) {
            $meta['fixbook'] = 'Add the publisher key on /updates/settings (or POST /agent/update/trust add_key) or set verify=warn';
            return ['status' => 'fail', 'message' => 'verify=enforce but no trusted key: every update is refused', 'meta' => $meta];
        }
        if (!$s['sodium']) {
            return ['status' => 'ok', 'message' => 'verify=warn: libsodium missing, signatures cannot be checked', 'meta' => $meta];
        }
        if ($s['trusted'] === 0) {
            return ['status' => 'ok', 'message' => 'verify=warn: no trusted publisher key configured yet', 'meta' => $meta];
        }
        return ['status' => 'ok', 'message' => 'verify=' . $s['mode'] . ', ' . $s['trusted'] . ' trusted key(s)', 'meta' => $meta];
    }

    public static function ensureDefaults(): void
    {
        if (self::$defaultsRegistered) {
            return;
        }
        self::$defaultsRegistered = true;

        self::register('platform.db', 'core', static function (): array {
            try {
                Database::pdo()->query('SELECT 1');
                return ['status' => 'ok', 'message' => 'database connection ok'];
            } catch (Throwable $e) {
                return ['status' => 'fail', 'message' => $e->getMessage()];
            }
        }, 'Database connect');

        self::register('platform.schema_ledger', 'core', static function (): array {
            try {
                if (!Database::tableExists('base_schema_migrations')) {
                    return [
                        'status' => 'fail',
                        'message' => 'base_schema_migrations missing (run schema migrate)',
                        'meta' => ['fixbook' => 'php bin/freesaas.php migrate run --format=json'],
                    ];
                }
                return ['status' => 'ok', 'message' => 'base_schema_migrations present'];
            } catch (Throwable $e) {
                return ['status' => 'fail', 'message' => $e->getMessage()];
            }
        }, 'Schema migrations ledger');

        self::register('platform.schema_pending', 'core', static function (): array {
            try {
                if (!class_exists('SchemaMigrator', false)) {
                    return ['status' => 'skipped', 'message' => 'SchemaMigrator not loaded'];
                }
                $setup = SchemaMigrator::setupStatus();
                if (empty($setup['needed'])) {
                    return [
                        'status' => 'ok',
                        'message' => 'schema up to date',
                        'meta' => $setup,
                    ];
                }
                return [
                    'status' => 'fail',
                    'message' => 'schema migrations pending: ' . (int)($setup['pending'] ?? 0),
                    'meta' => array_merge($setup, [
                        'fixbook' => 'php bin/freesaas.php migrate run --format=json (or session /db + core.db, or POST /agent/db/migrate/run + agent_token)',
                    ]),
                ];
            } catch (Throwable $e) {
                return ['status' => 'fail', 'message' => $e->getMessage()];
            }
        }, 'Pending schema migrations');

        self::register('platform.setup_key', 'core', static function (): array {
            SetupKey::purgeExpired();
            if (!SetupKey::exists()) {
                return ['status' => 'ok', 'message' => 'no setup.key'];
            }
            $age = SetupKey::ageSeconds() ?? 0;
            return [
                'status' => 'degraded',
                'message' => 'var/setup.key present — break-glass still active; clear after use',
                'meta' => [
                    'age_seconds' => $age,
                    'ttl_seconds' => SetupKey::TTL_SECONDS,
                    'fixbook' => 'php bin/freesaas.php setup-key clear',
                ],
            ];
        }, 'Setup break-glass key');

        self::register('platform.route_auth', 'core', static function (): array {
            $bad = [];
            foreach (ModuleManager::routes() as $path => $route) {
                if (!is_array($route)) {
                    continue;
                }
                $public = !empty($route['public']);
                $perm = $route['permission'] ?? null;
                $cap = $route['capability'] ?? null;
                if ($public && $perm) {
                    $bad[] = $path . ' (public+permission)';
                }
                if ($public && is_string($cap) && $cap !== '') {
                    $bad[] = $path . ' (public+capability)';
                }
            }
            $db = ModuleManager::routes()['/db'] ?? null;
            if (is_array($db) && !empty($db['public'])) {
                $bad[] = '/db must not be public';
            }
            if ($bad !== []) {
                return [
                    'status' => 'fail',
                    'message' => 'insecure route auth: ' . implode('; ', $bad),
                    'meta' => ['issues' => $bad],
                ];
            }
            return ['status' => 'ok', 'message' => 'no public+permission/capability traps'];
        }, 'Route auth hygiene');

        self::register('platform.config', 'core', static function (): array {
            $missing = [];
            foreach (['host', 'user_db', 'dbase'] as $k) {
                if (trim((string)Config::get('connect', $k, '')) === '') {
                    $missing[] = 'connect.' . $k;
                }
            }
            if ($missing !== []) {
                return [
                    'status' => 'fail',
                    'message' => 'missing config: ' . implode(', ', $missing),
                ];
            }
            return ['status' => 'ok', 'message' => 'critical config present'];
        }, 'Critical config');

        self::register('platform.robot_user', 'core', static function (): array {
            try {
                Auth::migrateLegacyRobotId();
                $id = Auth::robotConfiguredId();
                if ($id < 1) {
                    $ensured = Auth::ensureRobotUser();
                    $id = (int)($ensured['id'] ?? 0);
                    if ($id < 1) {
                        return [
                            'status' => 'degraded',
                            'message' => 'connect.robot_id unset — auto-DPS/news authors fall back to first director',
                            'meta' => [
                                'fixbook' => 'POST /agent/bootstrap (creates login=system) or /settings → System bot',
                            ],
                        ];
                    }
                    return [
                        'status' => 'ok',
                        'message' => 'connect.robot_id bound to #' . $id,
                        'meta' => ['robot_id' => $id, 'created' => !empty($ensured['created'])],
                    ];
                }
                if (class_exists('UsersRepository', false)) {
                    $row = UsersRepository::find($id);
                    if ($row === null) {
                        return [
                            'status' => 'degraded',
                            'message' => 'connect.robot_id=#' . $id . ' missing',
                            'meta' => [
                                'robot_id' => $id,
                                'fixbook' => 'php bin/freesaas.php bootstrap … or /settings → System bot',
                            ],
                        ];
                    }
                }
                // enabled=0 is intentional (no login); id is only used as author on writes.
                return [
                    'status' => 'ok',
                    'message' => 'connect.robot_id=#' . $id,
                    'meta' => ['robot_id' => $id],
                ];
            } catch (Throwable $e) {
                return ['status' => 'degraded', 'message' => $e->getMessage()];
            }
        }, 'System bot user');

        self::register('platform.blocked_modules', 'core', static function (): array {
            $blocked = [];
            foreach (ModuleManager::all() as $id => $meta) {
                if (!empty($meta['_block_reason'])) {
                    $blocked[] = $id . ': ' . (string)$meta['_block_reason'];
                }
            }
            if ($blocked === []) {
                return ['status' => 'ok', 'message' => 'no blocked modules'];
            }
            return [
                'status' => 'degraded',
                'message' => count($blocked) . ' blocked',
                'meta' => ['blocked' => $blocked],
            ];
        }, 'Blocked modules');

        self::register('platform.agent_token', 'core', static function (): array {
            if (!class_exists('AgentAuth', false)) {
                return [
                    'status' => 'skipped',
                    'error_code' => 'agent_auth_unavailable',
                    'message' => 'AgentAuth not loaded',
                ];
            }
            if (!AgentAuth::isConfigured()) {
                // Optional: CLI ops work without HTTP twin — do not roll up as degraded.
                return [
                    'status' => 'skipped',
                    'error_code' => 'agent_token_unconfigured',
                    'message' => 'app.agent_token not set — HTTP /agent/* disabled (CLI still works)',
                    'meta' => ['runbook' => 'Set app.agent_token in cfg/config.ini or Settings → Agent token'],
                ];
            }
            if (strlen(AgentAuth::configuredToken()) < 32) {
                return [
                    'status' => 'degraded',
                    'message' => 'agent_token is shorter than 32 chars; it is a root-equivalent credential',
                    'meta' => ['runbook' => 'Settings -> Agent token -> generate (48 hex chars)'],
                ];
            }
            return ['status' => 'ok', 'message' => 'agent_token configured'];
        }, 'HTTP agent API token');

        self::register('platform.secret_files', 'core', static function (): array {
            return self::secretFilesStatus();
        }, 'Config files not world-readable');

        self::register('platform.secrets', 'core', static function (): array {
            return self::secretsStatus();
        }, 'Sealed credentials (secret.key)');

        self::register('platform.update_trust', 'core', static function (): array {
            return self::updateTrustStatus();
        }, 'Update signature policy');

        self::register('platform.salts', 'core', static function (): array {
            $salt = (string)Config::get('salts', 'site', '');
            if (strlen($salt) < 16) {
                return [
                    'status' => 'degraded',
                    'message' => 'salts.site is empty/short; password hashes and signed links fall back to weak defaults',
                    'meta' => ['fixbook' => 'Set a random salts.site on NEW installs only — never rotate it on a live instance'],
                ];
            }
            return ['status' => 'ok', 'message' => 'salts.site present'];
        }, 'Site salt strength');

        self::register('platform.cron_stale', 'core', static function (): array {
            if (!class_exists('Cron', false)) {
                return ['status' => 'skipped', 'message' => 'Cron not loaded'];
            }
            if (!Cron::tablesReady()) {
                return [
                    'status' => 'degraded',
                    'message' => 'cron tables missing — run migrate',
                    'meta' => ['runbook' => 'php bin/freesaas.php migrate run --module=core --format=json'],
                ];
            }
            if (Cron::registered() === []) {
                return ['status' => 'ok', 'message' => 'no cron jobs registered'];
            }
            $hint = Cron::staleHint();
            if ($hint === null) {
                return ['status' => 'ok', 'message' => 'cron jobs recently ticked'];
            }
            return [
                'status' => 'degraded',
                'message' => $hint,
                'meta' => [
                    'runbook' => 'curl -H "X-FreeSaaS-Agent-Token: …" /cron/tick or php bin/freesaas.php cron tick',
                ],
            ];
        }, 'Platform cron tick freshness');

        // Auto: owned tables for each enabled module (from module.json tables[]).
        foreach (ModuleManager::all() as $id => $meta) {
            if (empty($meta['_enabled'])) {
                continue;
            }
            $tables = $meta['tables'] ?? [];
            if (!is_array($tables) || $tables === []) {
                continue;
            }
            $moduleId = (string)$id;
            $owned = [];
            foreach ($tables as $t) {
                if (is_string($t) && $t !== '') {
                    $owned[] = $t;
                }
            }
            if ($owned === []) {
                continue;
            }
            self::register('tables.' . $moduleId, $moduleId, static function () use ($owned, $moduleId): array {
                $missing = [];
                try {
                    foreach ($owned as $table) {
                        if (!Database::tableExists($table)) {
                            $missing[] = $table;
                        }
                    }
                } catch (Throwable $e) {
                    return ['status' => 'fail', 'message' => $e->getMessage()];
                }
                if ($missing !== []) {
                    return [
                        'status' => 'fail',
                        'message' => 'missing tables: ' . implode(', ', $missing),
                        'meta' => ['missing' => $missing],
                    ];
                }
                return [
                    'status' => 'ok',
                    'message' => count($owned) . ' owned table(s) present',
                    'meta' => ['tables' => $owned, 'module' => $moduleId],
                ];
            }, 'Owned tables');
        }
    }

    /**
     * @return array{
     *   status: string,
     *   liveness: string,
     *   readiness: string,
     *   checks: list<array{id:string,module:string,status:string,message:string,duration_ms:float,error_code?:string,meta?:array}>,
     *   summary: array{ok:int,degraded:int,fail:int,skipped:int}
     * }
     */
    public static function run(?string $moduleFilter = null): array
    {
        self::ensureDefaults();
        $filter = $moduleFilter !== null ? trim($moduleFilter) : '';
        $checks = [];
        $summary = ['ok' => 0, 'degraded' => 0, 'fail' => 0, 'skipped' => 0];

        foreach (self::$checks as $def) {
            if ($filter !== '' && $def['module'] !== $filter) {
                continue;
            }
            $t0 = microtime(true);
            try {
                $result = ($def['fn'])();
                if (!is_array($result)) {
                    $result = ['status' => 'fail', 'message' => 'check returned non-array'];
                }
            } catch (Throwable $e) {
                $result = ['status' => 'fail', 'message' => $e->getMessage()];
            }
            $status = strtolower((string)($result['status'] ?? 'fail'));
            if (!in_array($status, ['ok', 'degraded', 'fail', 'skipped'], true)) {
                $status = 'fail';
            }
            $row = [
                'id' => $def['id'],
                'module' => $def['module'],
                'status' => $status,
                'message' => (string)($result['message'] ?? $def['label'] ?? ''),
                'duration_ms' => round((microtime(true) - $t0) * 1000, 2),
            ];
            $code = trim((string)($result['error_code'] ?? ''));
            if ($code !== '') {
                $row['error_code'] = $code;
            }
            if (isset($result['meta']) && is_array($result['meta'])) {
                $row['meta'] = $result['meta'];
            }
            $checks[] = $row;
            $summary[$status] = ($summary[$status] ?? 0) + 1;
        }

        $liveness = 'ok';
        $readiness = 'ok';
        foreach ($checks as $c) {
            if ($c['id'] === 'platform.db' && $c['status'] === 'fail') {
                $readiness = 'fail';
            }
            if ($c['id'] === 'platform.config' && $c['status'] === 'fail') {
                $readiness = 'fail';
            }
        }
        if ($summary['fail'] > 0 && $readiness === 'ok') {
            // DB might be ok but module tables missing — still ready to serve app shell
            $readiness = 'ok';
        }
        if ($summary['fail'] > 0 && ($checks === [] || self::hasFailingPlatform($checks))) {
            $readiness = 'fail';
        }

        $status = 'ok';
        if ($summary['fail'] > 0) {
            $status = 'fail';
        } elseif ($summary['degraded'] > 0) {
            $status = 'degraded';
        }

        return [
            'status' => $status,
            'liveness' => $liveness,
            'readiness' => $readiness,
            'checks' => $checks,
            'summary' => $summary,
        ];
    }

    /**
     * @param list<array{id:string,status:string}> $checks
     */
    private static function hasFailingPlatform(array $checks): bool
    {
        foreach ($checks as $c) {
            if (strpos($c['id'], 'platform.') === 0 && $c['status'] === 'fail') {
                return true;
            }
        }
        return false;
    }
}
