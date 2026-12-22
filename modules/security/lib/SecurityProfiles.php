<?php
declare(strict_types=1);

/**
 * Deployment profiles: named sets of expected settings (`modules/security/profiles/*.json`).
 *
 * A profile changes nothing by itself. `diff()` compares it with the instance, `apply(…, dryRun)` shows or
 * writes the differences through Config::set (so every change is journaled as `policy.changed`). Without a
 * chosen profile (`[security] profile` absent) the instance behaves exactly as before: `standard` has no settings.
 * A profile is a configuration baseline, not a statement that the instance complies with any law.
 *
 * Setting: {section, key, module, value, default, op?: eq|ne, list?: bool}
 *  - op=ne: the setting must NOT equal `value` (a choice only the owner can make, never auto-applied);
 *  - list=true: comma list compared as a set;
 *  - a setting of a disabled module is skipped (nothing to configure there).
 */
final class SecurityProfiles
{
    public const DEFAULT = 'standard';

    /** @var array<string,array<string,mixed>>|null */
    private static $cache = null;

    public static function reset(): void
    {
        self::$cache = null;
    }

    /**
     * Profiles with `extends` resolved; later definitions of the same section.key override earlier ones.
     *
     * @return array<string,array<string,mixed>> id => {id,title,description,extends,settings[],required_checks[]}
     */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $raw = [];
        foreach (glob(__DIR__ . '/../profiles/*.json') ?: [] as $file) {
            $def = json_decode((string)file_get_contents($file), true);
            if (is_array($def) && preg_match('/^[a-z][a-z0-9_]*$/', (string)($def['id'] ?? '')) === 1) {
                $raw[(string)$def['id']] = $def;
            }
        }
        $out = [];
        foreach (array_keys($raw) as $id) {
            $out[$id] = self::resolve($id, $raw, []);
        }
        uasort($out, static fn (array $a, array $b): int => count($a['settings']) <=> count($b['settings']));

        return self::$cache = $out;
    }

    /**
     * @param array<string,array<string,mixed>> $raw
     * @param list<string>                       $seen
     * @return array<string,mixed>
     */
    private static function resolve(string $id, array $raw, array $seen): array
    {
        $def = $raw[$id];
        $settings = [];
        $required = [];
        $parent = (string)($def['extends'] ?? '');
        if ($parent !== '' && isset($raw[$parent]) && !in_array($parent, $seen, true)) {
            $p = self::resolve($parent, $raw, array_merge($seen, [$id]));
            foreach ($p['settings'] as $s) {
                $settings[$s['section'] . '.' . $s['key']] = $s;
            }
            $required = $p['required_checks'];
        }
        foreach (is_array($def['settings'] ?? null) ? $def['settings'] : [] as $s) {
            if (!is_array($s) || ($s['section'] ?? '') === '' || ($s['key'] ?? '') === '') {
                continue;
            }
            $s = [
                'section' => (string)$s['section'],
                'key' => (string)$s['key'],
                'module' => (string)($s['module'] ?? 'core'),
                'value' => (string)($s['value'] ?? ''),
                'default' => (string)($s['default'] ?? ''),
                'op' => ($s['op'] ?? 'eq') === 'ne' ? 'ne' : 'eq',
                'list' => !empty($s['list']),
            ];
            $settings[$s['section'] . '.' . $s['key']] = $s;
        }
        foreach (is_array($def['required_checks'] ?? null) ? $def['required_checks'] : [] as $c) {
            $required[] = (string)$c;
        }

        return [
            'id' => $id,
            'title' => (string)($def['title'] ?? $id),
            'description' => (string)($def['description'] ?? ''),
            'extends' => $parent,
            'settings' => array_values($settings),
            'required_checks' => array_values(array_unique($required)),
        ];
    }

    /** @return array<string,mixed>|null */
    public static function get(string $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    /** Profile id the owner chose with `apply` (or by hand); unknown or empty means `standard`. */
    public static function current(): string
    {
        $id = strtolower(trim((string)Config::get('security', 'profile', '')));

        return $id !== '' && self::get($id) !== null ? $id : self::DEFAULT;
    }

    /**
     * @return list<array{section:string,key:string,module:string,expected:string,op:string,current:string,effective:string,status:string,manual:bool}>
     *   status: match | differs | skipped (module of the setting is off)
     */
    public static function diff(string $id): array
    {
        $def = self::get($id);
        if ($def === null) {
            return [];
        }
        $out = [];
        foreach ($def['settings'] as $s) {
            $raw = Config::get($s['section'], $s['key'], null);
            $current = $raw === null ? '' : trim((string)$raw);
            $effective = $current === '' ? $s['default'] : $current;
            if (!self::moduleOn($s['module'])) {
                $status = 'skipped';
            } else {
                $same = self::same($effective, $s['value'], $s['list']);
                $status = ($s['op'] === 'ne' ? !$same : $same) ? 'match' : 'differs';
            }
            $out[] = [
                'section' => $s['section'],
                'key' => $s['key'],
                'module' => $s['module'],
                'expected' => $s['value'],
                'op' => $s['op'],
                'current' => $current,
                'effective' => $effective,
                'status' => $status,
                'manual' => $s['op'] === 'ne',
            ];
        }

        return $out;
    }

    /**
     * @return array{ok:bool,profile:string,dry_run:bool,changes:list<array<string,mixed>>,manual:list<array<string,mixed>>,error?:string}
     */
    public static function apply(string $id, bool $dryRun): array
    {
        if (self::get($id) === null) {
            return ['ok' => false, 'profile' => $id, 'dry_run' => $dryRun, 'changes' => [], 'manual' => [], 'error' => 'unknown_profile'];
        }
        $changes = [];
        $manual = [];
        foreach (self::diff($id) as $row) {
            if ($row['status'] !== 'differs') {
                continue;
            }
            if ($row['manual']) {
                $manual[] = $row;
                continue;
            }
            $changes[] = $row;
        }
        if (!$dryRun) {
            foreach ($changes as $row) {
                Config::set($row['section'], $row['key'], $row['expected']);
            }
            if (self::current() !== $id) {
                Config::set('security', 'profile', $id);
            }
            EventBus::emit('security.event', [
                'type' => 'policy.profile_applied',
                'severity' => 'warn',
                'data' => ['profile' => $id, 'changed' => count($changes), 'manual' => count($manual)],
            ]);
        }

        return ['ok' => true, 'profile' => $id, 'dry_run' => $dryRun, 'changes' => $changes, 'manual' => $manual];
    }

    private static function moduleOn(string $module): bool
    {
        return $module === '' || $module === 'core' || Config::moduleEnabled($module);
    }

    private static function same(string $a, string $b, bool $list): bool
    {
        if (!$list) {
            return strtolower($a) === strtolower($b);
        }
        $norm = static function (string $v): array {
            $p = array_values(array_filter(array_map(static fn (string $x): string => strtolower(trim($x)), explode(',', $v)), static fn (string $x): bool => $x !== ''));
            sort($p);

            return array_values(array_unique($p));
        };

        return $norm($a) === $norm($b);
    }
}
