<?php
declare(strict_types=1);

final class ModuleManager
{
    /** @var array<string, array> */
    private static $modules = [];

    /** @var array<string, array> */
    private static $routes = [];

    /** @var array<string, int> Rail group order; filled via registerMenuGroup() — never hardcode product keys here. */
    private static $menuGroupWeights = [];

    /** @var array<string, string> Default landing path per group key (optional 3rd arg of registerMenuGroup). */
    private static $menuGroupHomes = [];

    /** @var array<string, string> Optional emoji/glyph for a rail group (4th arg of registerMenuGroup). */
    private static $menuGroupIcons = [];

    public static function discover(): void
    {
        $root = base_path('modules');
        if (!is_dir($root)) {
            return;
        }
        foreach (glob($root . '/*/module.json') ?: [] as $manifestPath) {
            $json = file_get_contents($manifestPath);
            $data = json_decode((string)$json, true);
            if (!is_array($data) || empty($data['id'])) {
                continue;
            }
            $id = (string)$data['id'];
            $dir = dirname($manifestPath);
            $data['_dir'] = $dir;
            $data['_enabled'] = Config::moduleEnabled($id);
            self::$modules[$id] = $data;
        }
        ksort(self::$modules);
    }

    /**
     * Enabled modules in hard-requires order: dependencies first, then dependents.
     * Tie-break: core, then module id ASC. Listing via all() stays alphabetical.
     *
     * @return list<string>
     */
    public static function bootOrder(): array
    {
        $enabled = [];
        foreach (self::$modules as $id => $meta) {
            if (!empty($meta['_enabled'])) {
                $enabled[(string)$id] = $meta;
            }
        }
        if ($enabled === []) {
            return [];
        }

        $depsOf = static function (string $id) use ($enabled): array {
            $meta = $enabled[$id] ?? null;
            if ($meta === null) {
                return [];
            }
            $deps = [];
            $req = $meta['requires'] ?? [];
            if (!is_array($req)) {
                return [];
            }
            foreach ($req as $depId => $_) {
                $depId = (string)$depId;
                if ($depId !== '' && $depId !== $id && isset($enabled[$depId])) {
                    $deps[] = $depId;
                }
            }
            return $deps;
        };

        $sorted = [];
        $visiting = [];
        $visit = static function (string $id) use (&$visit, &$sorted, &$visiting, $depsOf): void {
            if (isset($sorted[$id])) {
                return;
            }
            if (isset($visiting[$id])) {
                return;
            }
            $visiting[$id] = true;
            $deps = $depsOf($id);
            usort($deps, 'strcmp');
            foreach ($deps as $dep) {
                $visit($dep);
            }
            unset($visiting[$id]);
            $sorted[$id] = true;
        };

        $ids = array_keys($enabled);
        usort($ids, static function (string $a, string $b): int {
            if ($a === 'core') {
                return -1;
            }
            if ($b === 'core') {
                return 1;
            }
            return strcmp($a, $b);
        });
        foreach ($ids as $id) {
            $visit($id);
        }
        return array_keys($sorted);
    }

    /**
     * Re-scan each modules/{id}/module.json (after UpdateEngine install of a new package).
     * Does not re-run bootstrap.php for newly appeared modules in this request.
     */
    public static function rediscover(): void
    {
        self::$modules = [];
        self::discover();
    }

    public static function bootEnabled(): void
    {
        foreach (self::bootOrder() as $id) {
            $meta = self::$modules[$id] ?? null;
            if (!is_array($meta) || empty($meta['_enabled'])) {
                continue;
            }
            if (!self::bootsInCurrentRuntime($id)) {
                // Keep config-enabled for admin UI / migrations; skip bootstrap in this role.
                self::$modules[$id]['_runtime_skip'] = true;
                continue;
            }
            $block = self::unmetRequiredDeps($id);
            if ($block !== null) {
                AppLog::warn('module', "Module '$id' blocked: $block", ['module' => $id]);
                self::$modules[$id]['_enabled'] = false;
                self::$modules[$id]['_block_reason'] = $block;
                continue;
            }
            $boot = $meta['_dir'] . '/bootstrap.php';
            if (is_file($boot)) {
                require_once $boot;
            }
        }
    }

    /**
     * Manifest runtime: admin | storefront | both.
     * Missing key defaults to admin (existing modules stay staff-only until opted in).
     */
    public static function runtimeOf(string $id): string
    {
        $meta = self::$modules[$id] ?? [];
        $r = strtolower(trim((string)($meta['runtime'] ?? 'admin')));
        if ($r === 'site' || $r === 'public') {
            $r = 'storefront';
        }
        if (!in_array($r, ['admin', 'storefront', 'both'], true)) {
            return 'admin';
        }
        return $r;
    }

    /** Whether this module's bootstrap should run for the current AppRuntime role. */
    public static function bootsInCurrentRuntime(string $id): bool
    {
        $r = self::runtimeOf($id);
        if ($r === 'both') {
            return true;
        }
        if (!class_exists('AppRuntime', false)) {
            return $r === 'admin';
        }
        return AppRuntime::isStorefront() ? ($r === 'storefront') : ($r === 'admin');
    }

    /** @return array<string, array> */
    public static function all(): array
    {
        return self::$modules;
    }

    public static function isEnabled(string $id): bool
    {
        if (empty(self::$modules[$id]['_enabled'])) {
            return false;
        }
        // Runtime-skipped modules are config-enabled but not booted in this process.
        if (!empty(self::$modules[$id]['_runtime_skip'])) {
            return false;
        }
        return true;
    }

    /** Config/registry enabled flag (ignores storefront runtime skip). */
    public static function isConfigEnabled(string $id): bool
    {
        return !empty(self::$modules[$id]['_enabled']);
    }

    public static function get(string $id): ?array
    {
        return self::$modules[$id] ?? null;
    }

    /**
     * Enable or disable a discovered module. Writes cfg/config.ini and syncs registry.
     * Enabling requires all hard deps (present, enabled, version) and runs that module's schema migrations.
     * Disabling refuses if other enabled modules require it.
     *
     * @return list<array{module:string,id:string,file:string,status:string,message?:string}>
     */
    public static function setEnabled(string $id, bool $enabled): array
    {
        if ($id === 'core') {
            throw new RuntimeException(t('app.module.err.core_locked'));
        }
        if (!isset(self::$modules[$id])) {
            throw new RuntimeException(t('app.module.err.not_found', ['id' => $id]));
        }

        if ($enabled) {
            $block = self::unmetRequiredDeps($id, true);
            if ($block !== null) {
                throw new RuntimeException($block);
            }
        } else {
            $dependents = self::enabledDependents($id);
            if ($dependents) {
                throw new RuntimeException(
                    t('app.module.err.has_dependents', ['id' => $id, 'modules' => implode(', ', $dependents)])
                );
            }
        }

        $report = [];
        if ($enabled) {
            // Schema first (no module-enabled gate) so connect installs tables, then flip flag.
            $report = SchemaMigrator::runModule($id);
            foreach ($report as $row) {
                if (($row['status'] ?? '') === 'error') {
                    throw new RuntimeException(
                        t('app.module.err.migration', [
                            'module' => (string)$row['module'],
                            'id' => (string)$row['id'],
                            'message' => (string)($row['message'] ?? 'error'),
                        ])
                    );
                }
            }
        }

        Config::setModuleEnabled($id, $enabled);
        self::$modules[$id]['_enabled'] = $enabled;
        if ($enabled) {
            unset(self::$modules[$id]['_block_reason']);
        }
        self::syncRegistry();
        return $report;
    }

    /**
     * uninstall.strategy from module.json: drop_owned (default) | leave_tables.
     */
    public static function uninstallStrategy(string $id): string
    {
        $meta = self::$modules[$id] ?? null;
        if ($meta === null) {
            return 'drop_owned';
        }
        $raw = $meta['uninstall'] ?? null;
        $strategy = '';
        if (is_array($raw)) {
            $strategy = strtolower(trim((string)($raw['strategy'] ?? '')));
        }
        if ($strategy === 'leave_tables') {
            return 'leave_tables';
        }
        return 'drop_owned';
    }

    /**
     * Declared table names from module.json → tables (valid identifiers only).
     * Semantics: exclusive ownership for dump/DROP on uninstall — not “tables this module uses”.
     * ALTER/index columns on another module’s tables must not appear here (document in TABLE_MAP).
     *
     * @return list<string>
     */
    public static function ownedTableList(string $id): array
    {
        $meta = self::$modules[$id] ?? null;
        if ($meta === null) {
            return [];
        }
        $out = [];
        foreach ($meta['tables'] ?? [] as $t) {
            if (!is_string($t) || $t === '' || !preg_match('/^[A-Za-z0-9_]+$/', $t)) {
                continue;
            }
            $out[] = $t;
        }
        return array_values(array_unique($out));
    }

    /**
     * Other discovered modules that also list $table in module.json → tables.
     *
     * @return list<string>
     */
    public static function otherOwnersOfTable(string $id, string $table): array
    {
        $others = [];
        foreach (self::$modules as $otherId => $_) {
            if ($otherId === $id) {
                continue;
            }
            if (in_array($table, self::ownedTableList($otherId), true)) {
                $others[] = $otherId;
            }
        }
        sort($others, SORT_STRING);
        return $others;
    }

    /**
     * Tables exclusively owned by this module (listed only in its module.json → tables).
     * Shared claims are excluded so uninstall never DROPs foreign core/product data.
     *
     * @return array{exclusive:list<string>, shared:array<string,list<string>>}
     */
    public static function exclusiveOwnedTables(string $id): array
    {
        $exclusive = [];
        $shared = [];
        foreach (self::ownedTableList($id) as $t) {
            $others = self::otherOwnersOfTable($id, $t);
            if ($others !== []) {
                $shared[$t] = $others;
            } else {
                $exclusive[] = $t;
            }
        }
        return ['exclusive' => $exclusive, 'shared' => $shared];
    }

    /** Platform folders that stay on disk: core always, updates as the self-update UI. */
    public static function isDiskPinned(string $id): bool
    {
        return $id === 'core' || $id === 'updates';
    }

    /**
     * Remove modules/<id>/ after uninstall or prune. Refuses core/updates and paths outside modules/.
     */
    public static function removeModuleCode(string $id): void
    {
        if (self::isDiskPinned($id)) {
            throw new RuntimeException(t('app.module.err.disk_pinned', ['id' => $id]));
        }
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
            throw new RuntimeException(t('app.module.err.not_found', ['id' => $id]));
        }
        $root = realpath(base_path('modules'));
        $dir = base_path('modules/' . $id);
        if ($root === false || !is_dir($dir)) {
            unset(self::$modules[$id]);
            return;
        }
        $real = realpath($dir);
        if ($real === false || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
            throw new RuntimeException(t('app.module.err.code_remove', ['id' => $id]));
        }
        self::deleteTree($real);
        if (is_dir($real)) {
            throw new RuntimeException(t('app.module.err.code_remove', ['id' => $id]));
        }
        unset(self::$modules[$id]);
    }

    /**
     * Disabled on-disk modules whose folders prune may remove.
     *
     * @return array{prune:list<string>,kept:array<string,string>}
     */
    public static function pruneDisabledPreview(): array
    {
        $frozen = [];
        if (class_exists('UpdateConfig', false) || is_file(base_path('app/Update/UpdateConfig.php'))) {
            if (!class_exists('UpdateConfig', false)) {
                require_once base_path('app/Update/_load.php');
            }
            $frozen = array_fill_keys(UpdateConfig::frozenModules(), true);
        }
        $needed = [];
        foreach (self::$modules as $otherId => $meta) {
            if ($otherId !== 'core' && !Config::moduleEnabled((string)$otherId)) {
                continue;
            }
            $req = $meta['requires'] ?? [];
            if (!is_array($req)) {
                continue;
            }
            foreach (array_keys($req) as $dep) {
                $needed[(string)$dep] = (string)$otherId;
            }
        }
        $prune = [];
        $kept = [];
        foreach (self::$modules as $id => $meta) {
            $id = (string)$id;
            if (self::isDiskPinned($id)) {
                continue;
            }
            if (!empty($meta['_enabled']) || Config::moduleEnabled($id)) {
                continue;
            }
            if (isset($frozen[$id])) {
                $kept[$id] = 'frozen';
                continue;
            }
            if (isset($needed[$id])) {
                $kept[$id] = 'required_by:' . $needed[$id];
                continue;
            }
            $prune[] = $id;
        }
        sort($prune);
        ksort($kept);
        return ['prune' => $prune, 'kept' => $kept];
    }

    /**
     * Delete folders of disabled modules. Tables stay. Requires confirm.
     *
     * @return array{ok:bool,removed:list<string>,kept:array<string,string>}
     */
    public static function pruneDisabled(bool $confirm, ?string $onlyId = null): array
    {
        if (!$confirm) {
            throw new RuntimeException(t('app.module.err.prune_confirm'));
        }
        $preview = self::pruneDisabledPreview();
        $ids = $preview['prune'];
        if ($onlyId !== null && $onlyId !== '') {
            if (self::isDiskPinned($onlyId)) {
                throw new RuntimeException(t('app.module.err.disk_pinned', ['id' => $onlyId]));
            }
            if (!in_array($onlyId, $ids, true)) {
                $why = $preview['kept'][$onlyId] ?? 'not_disabled';
                throw new RuntimeException(t('app.module.err.prune_kept', ['id' => $onlyId, 'why' => $why]));
            }
            $ids = [$onlyId];
        }
        $removed = [];
        foreach ($ids as $id) {
            self::removeModuleCode($id);
            $removed[] = $id;
        }
        self::rediscover();
        return ['ok' => true, 'removed' => $removed, 'kept' => $preview['kept']];
    }

    private static function deleteTree(string $dir): void
    {
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                self::deleteTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Real uninstall: mandatory dump of exclusively owned tables → DROP those → clear migration ledger →
     * disable + remove base_modules row + cfg/modules/{id}.ini + delete modules/<id>/.
     * Tables also claimed by another module are never dumped/DROPped (ownership ≠ usage).
     *
     * @return array{
     *   ok:bool,
     *   module:string,
     *   strategy:string,
     *   dump:?array,
     *   dropped:list<string>,
     *   skipped_shared:array<string,list<string>>,
     *   ledger_cleared:int,
     *   disabled:bool,
     *   dump_skipped:bool
     * }
     */
    public static function uninstall(string $id, bool $confirm): array
    {
        if (!$confirm) {
            throw new RuntimeException(t('app.module.err.uninstall_confirm'));
        }
        if ($id === 'core') {
            throw new RuntimeException(t('app.module.err.core_locked'));
        }
        if (self::isDiskPinned($id)) {
            throw new RuntimeException(t('app.module.err.disk_pinned', ['id' => $id]));
        }
        if (!isset(self::$modules[$id])) {
            throw new RuntimeException(t('app.module.err.not_found', ['id' => $id]));
        }

        $strategy = self::uninstallStrategy($id);
        if ($strategy === 'leave_tables') {
            throw new RuntimeException(t('app.module.err.uninstall_leave_tables', ['id' => $id]));
        }

        $dependents = self::enabledDependents($id);
        if ($dependents !== []) {
            throw new RuntimeException(
                t('app.module.err.uninstall_dependents', [
                    'id' => $id,
                    'modules' => implode(', ', $dependents),
                ])
            );
        }

        $ownership = self::exclusiveOwnedTables($id);
        $exclusive = $ownership['exclusive'];
        $skippedShared = $ownership['shared'];

        $dump = null;
        $dumpSkipped = true;
        try {
            $dump = DbTools::dumpModule($id);
            $dumpSkipped = !empty($dump['skipped']);
        } catch (Throwable $e) {
            // Only abort when exclusive owned tables exist — dumpModule already skips empty/shared.
            $existing = [];
            foreach ($exclusive as $t) {
                if (Database::tableExists($t)) {
                    $existing[] = $t;
                }
            }
            if ($existing !== []) {
                throw new RuntimeException(t('app.module.err.uninstall_dump', [
                    'id' => $id,
                    'message' => $e->getMessage(),
                ]));
            }
            $dumpSkipped = true;
        }

        $disabled = false;
        if (Config::moduleEnabled($id)) {
            self::setEnabled($id, false);
            $disabled = true;
        } else {
            self::$modules[$id]['_enabled'] = false;
            Config::setModuleEnabled($id, false);
        }

        $toDrop = [];
        foreach ($exclusive as $t) {
            if (Database::tableExists($t)) {
                $toDrop[] = $t;
            }
        }
        $dropped = [];
        if ($toDrop !== []) {
            $dropReport = DbTools::dropTables($toDrop);
            $dropped = is_array($dropReport['dropped'] ?? null) ? $dropReport['dropped'] : $toDrop;
        }

        $ledgerCleared = SchemaMigrator::clearModuleLedger($id);

        if (Database::tableExists('base_modules')) {
            $del = Database::pdo()->prepare('DELETE FROM base_modules WHERE id = ?');
            $del->execute([$id]);
        }

        $iniPath = base_path('cfg/modules/' . $id . '.ini');
        if (is_file($iniPath)) {
            @unlink($iniPath);
        }

        self::removeModuleCode($id);

        return [
            'ok' => true,
            'module' => $id,
            'strategy' => $strategy,
            'dump' => $dumpSkipped ? null : $dump,
            'dropped' => $dropped,
            'skipped_shared' => $skippedShared,
            'ledger_cleared' => $ledgerCleared,
            'disabled' => $disabled,
            'dump_skipped' => $dumpSkipped,
            'code_removed' => true,
        ];
    }

    /**
     * Full status for UI: deps, version checks, who depends on this module.
     *
     * @return array{
     *   enabled: bool,
     *   config_enabled: bool,
     *   can_toggle: bool,
     *   can_enable: bool,
     *   can_disable: bool,
     *   can_uninstall: bool,
     *   uninstall_strategy: string,
     *   block_reason: ?string,
     *   requires: list<array{id:string,constraint:string,optional:bool,present:bool,enabled:bool,version:?string,ok:bool,detail:string}>,
     *   required_by: list<string>,
     *   deps_ok: bool,
     *   migrations: list<array{id:string,status:string}>,
     *   migrations_pending: int
     * }
     */
    public static function status(string $id): array
    {
        $meta = self::$modules[$id] ?? null;
        if ($meta === null) {
            throw new InvalidArgumentException("Unknown module: $id");
        }

        $requires = self::collectDeps($id);
        $depsOk = true;
        foreach ($requires as $row) {
            if (!$row['optional'] && !$row['ok']) {
                $depsOk = false;
                break;
            }
        }

        $configEnabled = Config::moduleEnabled($id);
        $runtimeEnabled = !empty($meta['_enabled']);
        $block = $meta['_block_reason'] ?? null;
        if ($configEnabled && !$runtimeEnabled && $block === null) {
            $block = self::unmetRequiredDeps($id);
        }

        $requiredBy = self::enabledDependents($id);
        $isCore = ($id === 'core');
        $pinned = self::isDiskPinned($id);
        $strategy = self::uninstallStrategy($id);
        $migrations = SchemaMigrator::listModule($id);
        $pending = 0;
        foreach ($migrations as $m) {
            if ($m['status'] === 'pending') {
                $pending++;
            }
        }

        // Enabling/disabling a module is a director-level operation (mirrors ModulesAdmin).
        $canManage = !class_exists('Auth', false) || PHP_SAPI === 'cli' || Auth::capability('SUPERADMIN_ACCESS');

        return [
            'enabled' => $runtimeEnabled,
            'config_enabled' => $configEnabled,
            'can_toggle' => !$isCore && $canManage,
            'can_enable' => !$isCore && !$configEnabled && $depsOk && $canManage,
            'can_disable' => !$isCore && $configEnabled && $requiredBy === [] && $canManage,
            // Uninstall (DROP + remove folder) is the step after disable — never while the module is still on.
            'can_uninstall' => !$pinned && !$configEnabled && $strategy === 'drop_owned'
                && $requiredBy === [],
            'uninstall_strategy' => $strategy,
            'block_reason' => $block,
            'requires' => $requires,
            'required_by' => $requiredBy,
            'deps_ok' => $depsOk,
            'migrations' => $migrations,
            'migrations_pending' => $pending,
        ];
    }

    /**
     * @return list<array{id:string,constraint:string,optional:bool,present:bool,enabled:bool,version:?string,ok:bool,detail:string}>
     */
    public static function collectDeps(string $id): array
    {
        $meta = self::$modules[$id] ?? [];
        $rows = [];
        foreach (['requires' => false, 'optionalRequires' => true] as $key => $optional) {
            $map = $meta[$key] ?? [];
            if (!is_array($map)) {
                continue;
            }
            foreach ($map as $depId => $constraint) {
                $depId = (string)$depId;
                $constraint = trim((string)$constraint);
                $present = isset(self::$modules[$depId]);
                $depMeta = $present ? self::$modules[$depId] : null;
                $version = $present ? (string)($depMeta['version'] ?? '') : null;
                $enabled = $present && (
                    $depId === 'core'
                        ? true
                        : Config::moduleEnabled($depId)
                );

                $ok = true;
                $detail = '';
                if (!$present) {
                    $ok = false;
                    $detail = t('app.module.dep.missing');
                } elseif (!$enabled) {
                    $ok = false;
                    $detail = t('app.module.dep.disabled');
                } elseif ($constraint !== '' && $version !== null && $version !== '') {
                    if (!self::satisfiesConstraint($version, $constraint)) {
                        $ok = false;
                        $detail = t('app.module.dep.version_mismatch', ['version' => $version, 'constraint' => $constraint]);
                    } else {
                        $detail = "v$version · $constraint";
                    }
                } elseif ($constraint !== '') {
                    $detail = $version ? "v$version · $constraint" : $constraint;
                } elseif ($version) {
                    $detail = "v$version";
                } else {
                    $detail = 'ok';
                }

                $satisfied = $ok;
                if ($optional && !$ok) {
                    $detail = t('app.module.dep.optional', ['detail' => $detail]);
                }

                $rows[] = [
                    'id' => $depId,
                    'constraint' => $constraint,
                    'optional' => $optional,
                    'present' => $present,
                    'enabled' => $enabled,
                    'version' => $version !== '' ? $version : null,
                    'ok' => $optional ? true : $ok,
                    'satisfied' => $satisfied,
                    'detail' => $detail,
                ];
            }
        }
        return $rows;
    }

    /** First unmet hard dependency message, or null if ok. */
    public static function unmetRequiredDeps(string $id, bool $forEnable = false): ?string
    {
        foreach (self::collectDeps($id) as $row) {
            if ($row['optional']) {
                continue;
            }
            // When checking runtime boot, dep must be config-enabled (collectDeps already checks Config).
            // For enable UI, same rule: deps must already be on.
            if (!$row['present']) {
                return t('app.module.req.missing', ['id' => (string)$row['id']]);
            }
            if (!$row['enabled']) {
                return t('app.module.req.disabled', ['id' => (string)$row['id']]);
            }
            if ($row['constraint'] !== '' && $row['version'] !== null) {
                if (!self::satisfiesConstraint($row['version'], $row['constraint'])) {
                    return t('app.module.req.version', [
                        'id' => (string)$row['id'],
                        'constraint' => (string)$row['constraint'],
                        'version' => (string)$row['version'],
                    ]);
                }
            } elseif ($row['constraint'] !== '' && ($row['version'] === null || $row['version'] === '')) {
                return t('app.module.req.version_unknown', [
                    'id' => (string)$row['id'],
                    'constraint' => (string)$row['constraint'],
                ]);
            }
        }
        return null;
    }

    /** @return list<string> */
    public static function enabledDependents(string $id): array
    {
        $list = [];
        foreach (self::$modules as $otherId => $meta) {
            if ($otherId === $id) {
                continue;
            }
            if ($otherId !== 'core' && !Config::moduleEnabled($otherId)) {
                continue;
            }
            $req = $meta['requires'] ?? [];
            if (is_array($req) && array_key_exists($id, $req)) {
                $list[] = $otherId;
            }
        }
        sort($list);
        return $list;
    }

    /**
     * Semver-ish: supports >=, >, <=, <, =, ==, ^, ~ and bare version (=).
     */
    public static function satisfiesConstraint(string $version, string $constraint): bool
    {
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true;
        }
        $versionNorm = self::normalizeVersion($version);
        if ($versionNorm === null) {
            return false;
        }

        if (preg_match('/^(>=|<=|>|<|==|=|\^|~)\s*(.+)$/', $constraint, $m)) {
            $op = $m[1];
            $right = self::normalizeVersion($m[2]);
            if ($right === null) {
                return false;
            }
            if ($op === '^') {
                $upper = [$right[0] + 1, 0, 0];
                return self::cmpVersion($versionNorm, $right) >= 0
                    && self::cmpVersion($versionNorm, $upper) < 0;
            }
            if ($op === '~') {
                $upper = [$right[0], $right[1] + 1, 0];
                return self::cmpVersion($versionNorm, $right) >= 0
                    && self::cmpVersion($versionNorm, $upper) < 0;
            }
            $cmp = self::cmpVersion($versionNorm, $right);
            switch ($op) {
                case '>=': return $cmp >= 0;
                case '>':  return $cmp > 0;
                case '<=': return $cmp <= 0;
                case '<':  return $cmp < 0;
                case '=':
                case '==': return $cmp === 0;
            }
        }

        $right = self::normalizeVersion($constraint);
        if ($right === null) {
            return false;
        }
        return self::cmpVersion($versionNorm, $right) === 0;
    }

    /** @return array{0:int,1:int,2:int}|null */
    private static function normalizeVersion(string $v): ?array
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (!preg_match('/^v?(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $v, $m)) {
            return null;
        }
        return [(int)$m[1], (int)($m[2] ?? 0), (int)($m[3] ?? 0)];
    }

    /** @param array{0:int,1:int,2:int} $a @param array{0:int,1:int,2:int} $b */
    private static function cmpVersion(array $a, array $b): int
    {
        for ($i = 0; $i < 3; $i++) {
            if ($a[$i] < $b[$i]) {
                return -1;
            }
            if ($a[$i] > $b[$i]) {
                return 1;
            }
        }
        return 0;
    }

    public static function registerRoute(string $path, array $def): void
    {
        self::$routes[$path] = $def;
    }

    /** @return array<string, array> */
    public static function routes(): array
    {
        return self::$routes;
    }

    public static function syncRegistry(): void
    {
        if (!Database::tableExists('base_modules')) {
            return;
        }
        $pdo = Database::pdo();
        // Runs on every request: write only real changes (backups CDC journals every UPDATE).
        $rows = [];
        foreach ($pdo->query('SELECT id, name, version, enabled FROM base_modules') ?: [] as $row) {
            $rows[(string)$row['id']] = $row;
        }
        foreach (self::$modules as $id => $meta) {
            $enabled = !empty($meta['_enabled']) ? 1 : 0;
            $version = (string)($meta['version'] ?? '0.0.0');
            $name = (string)($meta['name'] ?? $id);
            $row = $rows[(string)$id] ?? null;
            if ($row !== null) {
                if ((string)$row['name'] === $name
                    && (string)$row['version'] === $version
                    && (int)$row['enabled'] === $enabled
                ) {
                    continue;
                }
                $upd = $pdo->prepare('UPDATE base_modules SET name=?, version=?, enabled=?, updated_at=? WHERE id=?');
                $upd->execute([$name, $version, $enabled, time(), $id]);
            } else {
                $ins = $pdo->prepare('INSERT INTO base_modules (id, name, version, enabled, installed_at, updated_at) VALUES (?,?,?,?,?,?)');
                $ins->execute([$id, $name, $version, $enabled, time(), time()]);
            }
        }
    }

    /**
     * @return list<array{path:string,title:string,group:string,group_key:string,kind:string,num:int,module:string,permission?:string}>
     */
    public static function menuItems(): array
    {
        $items = self::collectMenuItems();
        if (class_exists('MenuOrder', false)) {
            $items = MenuOrder::apply($items);
        }
        if (class_exists('EventBus', false)) {
            $payload = EventBus::emit('core.menu.items', ['items' => $items]);
            if (is_array($payload) && isset($payload['items']) && is_array($payload['items'])) {
                $out = [];
                foreach ($payload['items'] as $row) {
                    if (is_array($row)) {
                        $out[] = $row;
                    }
                }
                $items = $out;
            }
        }
        return $items;
    }

    /**
     * Default module menu order (ignores per-user prefs).
     *
     * @return list<array{path:string,title:string,group:string,group_key:string,kind:string,num:int,module:string,permission?:string}>
     */
    public static function menuItemsUnsorted(): array
    {
        return self::collectMenuItems();
    }

    /**
     * Register default rail position for a menu group key (module.json `menu[].group`).
     * Optional $homePath: click on the section title navigates there (must be a visible menu item).
     * Optional $icon: short emoji/glyph for the section title (shown when rail.icons is on).
     * Call from the owning module's bootstrap.php. First registration wins (shared groups: core only).
     * Do not add product module keys to ModuleManager itself.
     */
    public static function registerMenuGroup(string $groupKey, int $weight, ?string $homePath = null, ?string $icon = null): void
    {
        $groupKey = trim($groupKey);
        if ($groupKey === '') {
            return;
        }
        if (!isset(self::$menuGroupWeights[$groupKey])) {
            self::$menuGroupWeights[$groupKey] = $weight;
        }
        $home = $homePath !== null ? trim($homePath) : '';
        self::registerMenuGroupHome($groupKey, $home);
        $glyph = $icon !== null ? self::normalizeMenuIcon($icon) : '';
        if ($glyph !== '' && !isset(self::$menuGroupIcons[$groupKey])) {
            self::$menuGroupIcons[$groupKey] = $glyph;
        }
    }

    /**
     * Default rail group order (keys from registerMenuGroup / module bootstraps).
     *
     * @return array<string,int>
     */
    public static function menuGroupWeights(): array
    {
        return self::$menuGroupWeights;
    }

    /**
     * Landing path for a shared rail group. First non-empty registration wins.
     * Product modules may set the home of a core.menu.group.* key without re-registering weight/icon.
     */
    public static function registerMenuGroupHome(string $groupKey, string $homePath): void
    {
        $groupKey = trim($groupKey);
        $home = trim($homePath);
        if ($groupKey === '' || $home === '' || isset(self::$menuGroupHomes[$groupKey])) {
            return;
        }
        self::$menuGroupHomes[$groupKey] = $home;
    }

    /**
     * Landing href for a menu group key, if registered.
     */
    public static function menuGroupHome(string $groupKey): ?string
    {
        $groupKey = trim($groupKey);
        if ($groupKey === '' || !isset(self::$menuGroupHomes[$groupKey])) {
            return null;
        }
        return self::$menuGroupHomes[$groupKey];
    }

    /**
     * Optional emoji/glyph for a menu group key, if registered.
     */
    public static function menuGroupIcon(string $groupKey): string
    {
        $groupKey = trim($groupKey);
        if ($groupKey === '' || !isset(self::$menuGroupIcons[$groupKey])) {
            return '';
        }
        return self::$menuGroupIcons[$groupKey];
    }

    /** Normalize menu[].icon / registerMenuGroup icon (short emoji/glyph). */
    private static function normalizeMenuIcon(string $icon): string
    {
        $icon = trim($icon);
        if ($icon === '') {
            return '';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($icon, 0, 4, 'UTF-8');
        }
        return strlen($icon) > 16 ? substr($icon, 0, 16) : $icon;
    }

    /** Fallback icon when menu[].icon is empty (settings/prefs only). */
    private static function fallbackMenuIcon(string $kind, string $pathOnly): string
    {
        if ($kind === 'settings' && (
            $pathOnly === '/settings'
            || preg_match('#/settings$#', $pathOnly)
            || preg_match('#/prefs$#', $pathOnly)
        )) {
            return '⚙️';
        }
        return '';
    }

    /**
     * Menu item kind → rail order within a group: work, then rare CRUDs, then settings.
     *
     * @return array<string,int>
     */
    private static function menuKindWeights(): array
    {
        return ['work' => 0, 'crud' => 1, 'settings' => 2];
    }

    /**
     * Resolve menu[].kind (work|crud|settings).
     * Auto-settings: /settings, /…/settings, /…/prefs; or title key …menu.settings|prefs.
     */
    private static function resolveMenuKind(array $row, string $path): string
    {
        $kind = strtolower(trim((string)($row['kind'] ?? '')));
        $weights = self::menuKindWeights();
        if (isset($weights[$kind])) {
            return $kind;
        }
        $pathOnly = parse_url($path, PHP_URL_PATH);
        $pathOnly = is_string($pathOnly) && $pathOnly !== '' ? $pathOnly : $path;
        $pathOnly = rtrim($pathOnly, '/') ?: '/';
        if ($pathOnly === '/settings'
            || preg_match('#^/[^/]+/settings$#', $pathOnly)
            || preg_match('#^/[^/]+/prefs$#', $pathOnly)
        ) {
            return 'settings';
        }
        $titleKey = strtolower(trim((string)($row['title'] ?? '')));
        if ($titleKey !== '' && preg_match('#\.(menu\.)?(settings|prefs)$#', $titleKey)) {
            return 'settings';
        }
        return 'work';
    }

    /**
     * @return list<array{path:string,title:string,group:string,group_key:string,kind:string,num:int,module:string,icon:string,permission?:string}>
     */
    private static function collectMenuItems(): array
    {
        $items = [];
        $weights = self::menuGroupWeights();
        $kindWeights = self::menuKindWeights();
        foreach (self::$modules as $id => $meta) {
            if (empty($meta['_enabled'])) {
                continue;
            }
            $menu = $meta['menu'] ?? [];
            if (!is_array($menu)) {
                continue;
            }
            foreach ($menu as $row) {
                if (!is_array($row) || empty($row['path']) || empty($row['title'])) {
                    continue;
                }
                $when = trim((string)($row['when'] ?? ''));
                if ($when !== '' && !self::isEnabled($when)) {
                    continue;
                }
                // Optional ini feature flag: "when_config": "section.key" (truthy 1|true|yes|on).
                $whenConfig = trim((string)($row['when_config'] ?? ''));
                if ($whenConfig !== '' && str_contains($whenConfig, '.')) {
                    [$cfgSection, $cfgKey] = explode('.', $whenConfig, 2);
                    $cfgVal = strtolower(trim((string)Config::get($cfgSection, $cfgKey, '0')));
                    if (!in_array($cfgVal, ['1', 'true', 'yes', 'on'], true)) {
                        continue;
                    }
                }
                $path = (string)$row['path'];
                $capability = isset($row['capability']) ? (string)$row['capability'] : '';
                if ($capability === '') {
                    $routePath = parse_url($path, PHP_URL_PATH);
                    $routePath = is_string($routePath) && $routePath !== '' ? $routePath : $path;
                    $route = self::$routes[$routePath] ?? null;
                    if (is_array($route) && isset($route['capability']) && is_string($route['capability'])) {
                        $capability = $route['capability'];
                    }
                }
                if ($capability !== '' && (!Auth::check() || !Auth::capability($capability))) {
                    continue;
                }
                $permission = isset($row['permission']) ? (string)$row['permission'] : self::routePermissionForPath($path);
                if ($permission !== null && (!Auth::check() || !Auth::canSeeInMenu($permission))) {
                    continue;
                }
                $groupKey = (string)($row['group'] ?? $id);
                $kind = self::resolveMenuKind($row, $path);
                $num = (int)($row['num'] ?? 100);
                // Primary settings screens sink to the bottom of the settings band
                // even when newer modules register mid-range nums.
                $pathOnly = parse_url($path, PHP_URL_PATH);
                $pathOnly = is_string($pathOnly) && $pathOnly !== '' ? $pathOnly : $path;
                $pathOnly = rtrim($pathOnly, '/') ?: '/';
                $isPrimarySettings = $kind === 'settings' && (
                    $pathOnly === '/settings'
                    || preg_match('#/settings$#', $pathOnly)
                    || preg_match('#/prefs$#', $pathOnly)
                );
                if ($isPrimarySettings && $num < 9000) {
                    // Exact /settings sinks below other …/settings items in the system group.
                    $num += ($pathOnly === '/settings') ? 9900 : 9000;
                }
                $icon = self::normalizeMenuIcon((string)($row['icon'] ?? ''));
                if ($icon === '') {
                    $icon = self::fallbackMenuIcon($kind, $pathOnly);
                }
                $item = [
                    'path' => $path,
                    'title' => t((string)$row['title']),
                    'group' => t($groupKey),
                    'group_key' => $groupKey,
                    'kind' => $kind,
                    'num' => $num,
                    'module' => $id,
                    'icon' => $icon,
                    'glyph' => is_string($row['glyph'] ?? null) ? trim($row['glyph']) : '',
                ];
                if ($permission !== null) {
                    $item['permission'] = $permission;
                }
                $items[] = $item;
            }
        }

        // Same translated label → one rail section (min weight among keys that share the label).
        $labelWeight = [];
        $labelKey = [];
        foreach ($items as $item) {
            $label = (string)$item['group'];
            $w = $weights[$item['group_key']] ?? 1000;
            if (!isset($labelWeight[$label]) || $w < $labelWeight[$label]) {
                $labelWeight[$label] = $w;
                $labelKey[$label] = (string)$item['group_key'];
            }
        }
        foreach ($items as &$item) {
            $label = (string)$item['group'];
            if (isset($labelKey[$label])) {
                $item['group_key'] = $labelKey[$label];
            }
        }
        unset($item);

        usort($items, static function ($a, $b) use ($labelWeight, $kindWeights) {
            $wa = $labelWeight[$a['group']] ?? 1000;
            $wb = $labelWeight[$b['group']] ?? 1000;
            if ($wa !== $wb) {
                return $wa <=> $wb;
            }
            if ($a['group'] !== $b['group']) {
                return strcmp($a['group'], $b['group']);
            }
            $ka = $kindWeights[$a['kind']] ?? 0;
            $kb = $kindWeights[$b['kind']] ?? 0;
            if ($ka !== $kb) {
                return $ka <=> $kb;
            }
            if ($a['num'] !== $b['num']) {
                return $a['num'] <=> $b['num'];
            }
            return strcmp($a['title'], $b['title']);
        });
        return $items;
    }

    /** Resolve route permission for a menu href (query string ignored). */
    private static function routePermissionForPath(string $href): ?string
    {
        $route = self::routeForPath($href);
        if ($route === null) {
            return null;
        }
        $perm = $route['permission'] ?? null;
        return is_string($perm) && $perm !== '' ? $perm : null;
    }

    /**
     * Exact route row for a path (query ignored), or null.
     *
     * @return array<string,mixed>|null
     */
    public static function routeForPath(string $href): ?array
    {
        $path = parse_url($href, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : $href;
        $path = rtrim($path, '/') ?: '/';
        $route = self::$routes[$path] ?? self::$routes[$href] ?? null;
        return is_array($route) ? $route : null;
    }

    /**
     * Whether the current user may open this path (permission + capability).
     * Auth-only routes (no permission) pass when logged in. Unknown paths: false.
     */
    public static function canAccessPath(string $href): bool
    {
        if (!class_exists('Auth', false) || !Auth::check()) {
            return false;
        }
        $path = parse_url($href, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : $href;
        $path = rtrim($path, '/') ?: '/';
        if ($path === '/') {
            return Auth::can('core.home') || Auth::isSuperAdmin();
        }
        $route = self::routeForPath($path);
        if ($route === null) {
            // Parameterized routes: try menu ACL (already filtered).
            foreach (self::menuItems() as $item) {
                $itemPath = parse_url((string)$item['path'], PHP_URL_PATH);
                $itemPath = is_string($itemPath) && $itemPath !== '' ? $itemPath : (string)$item['path'];
                $itemPath = rtrim($itemPath, '/') ?: '/';
                if ($itemPath === $path) {
                    return true;
                }
            }
            return false;
        }
        if (!empty($route['public'])) {
            return true;
        }
        $moduleId = $route['module'] ?? null;
        if (is_string($moduleId) && $moduleId !== '' && !self::isEnabled($moduleId)) {
            return false;
        }
        $capability = $route['capability'] ?? null;
        if (is_string($capability) && $capability !== '' && !Auth::capability($capability)) {
            return false;
        }
        $perm = $route['permission'] ?? null;
        if (is_string($perm) && $perm !== '' && !Auth::can($perm)) {
            return false;
        }
        return true;
    }

    /** @return array<string, list<array>> */
    public static function menuGrouped(): array
    {
        $grouped = [];
        foreach (self::menuItems() as $item) {
            $grouped[$item['group']][] = $item;
        }
        return $grouped;
    }

    /**
     * Rail menu: every `kind=settings` item of a section collapses into one «Settings» link.
     * The other settings screens of that section stay reachable as tabs on those pages.
     *
     * @return list<array<string,mixed>>
     */
    public static function menuItemsForRail(): array
    {
        $items = self::menuItems();
        $byGroup = [];
        foreach ($items as $i => $item) {
            if (($item['kind'] ?? '') !== 'settings') {
                continue;
            }
            $byGroup[(string)($item['group_key'] ?? '')][] = $i;
        }
        $drop = [];
        $replace = [];
        foreach ($byGroup as $indexes) {
            if ($indexes === []) {
                continue;
            }
            $tabs = [];
            foreach ($indexes as $i) {
                $tabs[] = $items[$i];
            }
            $landing = self::settingsLanding($tabs);
            $first = $tabs[0];
            $paths = [];
            foreach ($tabs as $tab) {
                $paths[] = self::menuPathOnly((string)$tab['path']);
            }
            $replace[$indexes[0]] = [
                'path' => (string)$landing['path'],
                'title' => t('core.menu.settings'),
                'group' => (string)$first['group'],
                'group_key' => (string)$first['group_key'],
                'kind' => 'settings',
                'num' => (int)$first['num'],
                'module' => (string)$landing['module'],
                'icon' => '⚙️',
                'glyph' => class_exists('ModuleIcons', false) ? ModuleIcons::RAIL_SETTINGS_GLYPH : '',
                'settings_paths' => $paths,
            ];
            foreach ($indexes as $n => $i) {
                if ($n > 0) {
                    $drop[$i] = true;
                }
            }
        }
        $out = [];
        foreach ($items as $i => $item) {
            if (isset($drop[$i])) {
                continue;
            }
            $out[] = $replace[$i] ?? $item;
        }

        return $out;
    }

    /**
     * Settings screens of the rail section that owns $path, or empty when $path is not one of them.
     *
     * @return list<array{path:string,title:string,active:bool}>
     */
    public static function settingsTabsForPath(string $path): array
    {
        $path = self::menuPathOnly($path);
        $items = self::menuItems();
        $group = '';
        foreach ($items as $item) {
            if (($item['kind'] ?? '') !== 'settings') {
                continue;
            }
            if (self::menuPathOnly((string)$item['path']) === $path) {
                $group = (string)($item['group_key'] ?? '');
                break;
            }
        }
        if ($group === '') {
            return [];
        }
        $tabs = [];
        foreach ($items as $item) {
            if (($item['kind'] ?? '') !== 'settings' || (string)($item['group_key'] ?? '') !== $group) {
                continue;
            }
            $tabPath = self::menuPathOnly((string)$item['path']);
            $tabs[] = [
                'path' => (string)$item['path'],
                'title' => (string)$item['title'],
                'active' => $tabPath === $path,
            ];
        }

        return count($tabs) >= 2 ? $tabs : [];
    }

    /**
     * @param list<array<string,mixed>> $tabs
     * @return array<string,mixed>
     */
    private static function settingsLanding(array $tabs): array
    {
        foreach ($tabs as $tab) {
            if (self::menuPathOnly((string)$tab['path']) === '/settings') {
                return $tab;
            }
        }
        foreach (['#/settings$#', '#/prefs$#'] as $primary) {
            foreach ($tabs as $tab) {
                if (preg_match($primary, self::menuPathOnly((string)$tab['path'])) === 1) {
                    return $tab;
                }
            }
        }

        return $tabs[0];
    }

    private static function menuPathOnly(string $path): string
    {
        $only = parse_url($path, PHP_URL_PATH);
        $only = is_string($only) && $only !== '' ? $only : $path;

        return rtrim($only, '/') ?: '/';
    }
}
