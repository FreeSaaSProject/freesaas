<?php
declare(strict_types=1);

require_once __DIR__ . '/OnecConfiguration.php';
require_once dirname(__DIR__, 2) . '/import/lib/ImportExtensions.php';

/**
 * Registry of 1C configuration plugins (type=onec modules), the contract validator and the optional
 * source-name overrides (`var/onec/overrides/<id>.json`).
 *
 * Overrides exist because the real names of a configuration's objects are only known once someone looks at its
 * `$metadata`: they may rename the entity set, the key/cursor field and the source name of a field the plugin
 * ALREADY lists. They can never add a field, change its class or lift an allowlist.
 */
final class OnecConfigurations
{
    public const SINKS = [
        'client', 'staff', 'service', 'procedure', 'cash_move', 'refund',
        'branch', 'unit', 'procedure_type', 'category', 'cabinet', 'stock', 'promo_source', 'price', 'norm',
        'shift', 'appointment', 'certificate', 'accrual', 'call',
        'ins_agree', 'ins_kind', 'ins_policy', 'ins_visit',
    ];
    public const CLASSES = ['public', 'internal', 'personal', 'health', 'financial'];
    public const PSEUDO = ['keep', 'input', 'drop'];

    /** @var array<string,array{module:string,config:OnecConfiguration}> */
    private static array $items = [];

    private static bool $collected = false;

    public static function register(OnecConfiguration $config, string $module): void
    {
        $id = strtolower(trim($config->id()));
        if ($id === '' || $module === '') {
            return;
        }
        self::$items[$id] = ['module' => $module, 'config' => $config];
    }

    /** Collect plugins that answer the EventBus hook `onec.configurations` (payload `configurations`: list of objects). */
    public static function collectFromEventBus(): void
    {
        if (self::$collected) {
            return;
        }
        self::$collected = true;
        if (!class_exists('EventBus', false)) {
            return;
        }
        $res = EventBus::emit('onec.configurations', ['configurations' => []]);
        foreach (is_array($res['configurations'] ?? null) ? $res['configurations'] : [] as $row) {
            if (is_array($row) && ($row['config'] ?? null) instanceof OnecConfiguration) {
                self::register($row['config'], (string)($row['module'] ?? ''));
            } elseif ($row instanceof OnecConfiguration) {
                self::register($row, 'unknown');
            }
        }
    }

    /** Forget everything (tests). */
    public static function reset(): void
    {
        self::$items = [];
        self::$collected = false;
    }

    /** @return list<string> */
    public static function ids(): array
    {
        self::collectFromEventBus();

        return array_keys(self::$items);
    }

    public static function get(string $id): ?OnecConfiguration
    {
        self::collectFromEventBus();

        return self::$items[strtolower(trim($id))]['config'] ?? null;
    }

    public static function moduleOf(string $id): string
    {
        self::collectFromEventBus();

        return self::$items[strtolower(trim($id))]['module'] ?? '';
    }

    /**
     * Plugins whose `sniff()` accepts these entity sets.
     *
     * @param list<string> $entitySets
     * @return list<string>
     */
    public static function detect(array $entitySets): array
    {
        $out = [];
        foreach (self::ids() as $id) {
            try {
                if (self::$items[$id]['config']->sniff($entitySets)) {
                    $out[] = $id;
                }
            } catch (Throwable $e) {
                error_log('[onec] sniff failed for ' . $id);
            }
        }

        return $out;
    }

    /**
     * Entity definitions of a plugin with the overrides applied.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function entityDefs(OnecConfiguration $config): array
    {
        $defs = $config->entities();
        $ov = self::overrides($config->id());
        foreach ($ov as $entity => $o) {
            if (!isset($defs[$entity]) || !is_array($o)) {
                continue;
            }
            if (isset($o['set']) && self::validName($o['set'])) {
                $defs[$entity]['set'] = (string)$o['set'];
            }
            if (isset($o['key']) && self::validName($o['key'])) {
                $defs[$entity]['key'] = (string)$o['key'];
            }
            if (isset($o['cursor_field']) && self::validName($o['cursor_field']) && ($defs[$entity]['cursor']['type'] ?? '') === 'datetime') {
                $defs[$entity]['cursor']['field'] = (string)$o['cursor_field'];
            }
            if (is_array($o['fields'] ?? null)) {
                foreach ($o['fields'] as $canonical => $src) {
                    if (isset($defs[$entity]['fields'][$canonical]) && self::validSrc($src)) {
                        $defs[$entity]['fields'][$canonical]['src'] = (string)$src;
                    }
                }
            }
            foreach (is_array($o['lookups'] ?? null) ? $o['lookups'] : [] as $name => $lo) {
                if (!isset($defs[$entity]['lookups'][$name]) || !is_array($lo)) {
                    continue;
                }
                if (isset($lo['set']) && self::validName($lo['set'])) {
                    $defs[$entity]['lookups'][$name]['set'] = (string)$lo['set'];
                }
                foreach (is_array($lo['fields'] ?? null) ? $lo['fields'] : [] as $canonical => $src) {
                    if (isset($defs[$entity]['lookups'][$name]['fields'][$canonical]) && self::validSrc($src)) {
                        $defs[$entity]['lookups'][$name]['fields'][$canonical]['src'] = (string)$src;
                    }
                }
            }
        }

        return $defs;
    }

    /** @return array<string,mixed> entity => override */
    public static function overrides(string $configId): array
    {
        if (!preg_match('/^[a-z0-9_]{2,32}$/', $configId)) {
            return [];
        }
        $file = base_path('var/onec/overrides/' . $configId . '.json');
        if (!is_file($file) || filesize($file) > 262144) {
            return [];
        }
        $j = json_decode((string)file_get_contents($file), true);

        return is_array($j['entities'] ?? null) ? $j['entities'] : [];
    }

    /** @param mixed $v */
    private static function validName($v): bool
    {
        return is_string($v) && preg_match('/^[\p{L}\p{N}_.]{1,100}$/u', $v) === 1;
    }

    /**
     * A field source: a property, or `TabularPart/Property` for one column of a tabular section.
     *
     * @param mixed $v
     */
    private static function validSrc($v): bool
    {
        return self::validName($v) || (is_string($v) && preg_match('#^[\p{L}\p{N}_]{1,60}/[\p{L}\p{N}_]{1,60}$#u', $v) === 1);
    }

    /**
     * Contract check. An invalid plugin is refused by the hub (never synced) and fails the plugin test.
     *
     * @return list<string> human-readable problems, empty when valid
     */
    public static function validate(OnecConfiguration $config): array
    {
        $err = [];
        $id = $config->id();
        if (preg_match('/^[a-z0-9_]{2,32}$/', $id) !== 1) {
            $err[] = 'id';
        }
        if ($config->labelKey() === '') {
            $err[] = 'label_key';
        }
        $deny = class_exists('ImportMinimizer', false) ? ImportMinimizer::DENY : [];
        $defs = self::entityDefs($config);
        if ($defs === []) {
            $err[] = 'no entities';
        }
        foreach ($defs as $entity => $def) {
            $p = $id . '.' . $entity;
            if (preg_match('/^[a-z_]{2,24}$/', (string)$entity) !== 1) {
                $err[] = $p . ': entity id';
            }
            if (!in_array($def['sink'] ?? '', self::SINKS, true)) {
                $err[] = $p . ': sink';
            }
            foreach (['set', 'key'] as $k) {
                if (!self::validName($def[$k] ?? null)) {
                    $err[] = $p . ': ' . $k;
                }
            }
            $cursor = $def['cursor'] ?? null;
            if (!is_array($cursor) || !in_array($cursor['type'] ?? '', ['datetime', 'full'], true)
                || (($cursor['type'] ?? '') === 'datetime' && !self::validName($cursor['field'] ?? null))) {
                $err[] = $p . ': cursor';
            }
            $sink = (string)($def['sink'] ?? '');
            $ledger = $def['ledger'] ?? null;
            if (in_array($sink, ['cash_move', 'refund'], true) && !in_array($ledger, ['in', 'out', 'refund'], true)) {
                $err[] = $p . ': ledger';
            }
            if (!in_array($sink, ['cash_move', 'refund'], true) && $ledger !== null) {
                $err[] = $p . ': ledger on a non-cash sink';
            }
            $err = array_merge($err, self::validateQuery($p, $def));
            foreach ((array)($def['lookups'] ?? []) as $lname => $l) {
                $lp = $p . '.lookups.' . $lname;
                if (preg_match('/^[a-z_]{2,24}$/', (string)$lname) !== 1 || !is_array($l) || !self::validName($l['set'] ?? null)
                    || !self::validName($l['key'] ?? null) || !is_array($l['fields'] ?? null) || $l['fields'] === []) {
                    $err[] = $lp . ': lookup';
                    continue;
                }
                if (isset($l['match']) && !isset($def['fields'][$l['match']])) {
                    $err[] = $lp . ': match';
                }
                $err = array_merge($err, self::validateQuery($lp, $l), self::validateFields($lp, $l['fields'], $sink, $deny));
            }
            if (!is_array($def['fields'] ?? null) || $def['fields'] === []) {
                $err[] = $p . ': fields';
                continue;
            }
            $err = array_merge($err, self::validateFields($p, $def['fields'], $sink, $deny));
        }
        $known = [];
        foreach ($config->entities() as $def) {
            $known[] = $def['set'] ?? '';
            foreach ((array)($def['lookups'] ?? []) as $l) {
                $known[] = $l['set'] ?? '';
            }
        }
        foreach (array_keys($config->fixtures()) as $set) {
            if (!in_array($set, $known, true)) {
                $err[] = 'fixture for an unknown set ' . $set;
            }
        }

        return $err;
    }

    /**
     * @param array<string,mixed> $def
     * @return list<string>
     */
    private static function validateQuery(string $p, array $def): array
    {
        $err = [];
        foreach ((array)($def['order'] ?? []) as $o) {
            if (!self::validName($o)) {
                $err[] = $p . ': order';
            }
        }
        foreach ((array)($def['filter'] ?? []) as $f) {
            if (!is_array($f) || !self::validName($f['field'] ?? null) || !in_array($f['op'] ?? 'eq', ['eq', 'ne', 'gt', 'startswith'], true)
                || !in_array($f['type'] ?? 'string', ['string', 'guid', 'cast', 'bool', 'number'], true)) {
                $err[] = $p . ': filter';
                continue;
            }
            if (isset($f['from_lookup']) && !isset($def['lookups'][$f['from_lookup'][0] ?? '']['fields'][$f['from_lookup'][1] ?? ''])) {
                $err[] = $p . ': filter lookup';
            }
        }
        return $err;
    }

    /**
     * @param array<string,mixed> $fields
     * @param list<string> $deny
     * @return list<string>
     */
    private static function validateFields(string $p, array $fields, string $sink, array $deny): array
    {
        $err = [];
        foreach ($fields as $canonical => $f) {
            $fp = $p . '.' . $canonical;
            if (preg_match('/^[a-z_]{2,40}$/', (string)$canonical) !== 1) {
                $err[] = $fp . ': canonical key';
            }
            if (!is_array($f) || !self::validSrc($f['src'] ?? null)) {
                $err[] = $fp . ': src';
                continue;
            }
            $class = (string)($f['class'] ?? '');
            $pseudo = (string)($f['pseudo'] ?? '');
            if (!in_array($class, self::CLASSES, true)) {
                $err[] = $fp . ': class';
            }
            if (!in_array($pseudo, self::PSEUDO, true)) {
                $err[] = $fp . ': pseudo';
            }
            if (in_array($class, ['personal', 'health'], true) && $pseudo === 'keep') {
                $err[] = $fp . ': a personal/health field cannot be kept as is';
            }
            if ($class === 'health' && $pseudo !== 'drop') {
                $err[] = $fp . ': a health field is always dropped in the pseudonymized mode';
            }
            if (in_array(strtolower((string)$canonical), $deny, true) && $pseudo === 'keep'
                && !($sink === 'service' && $canonical === 'name' && $class === 'public')) {
                $err[] = $fp . ': an identifying canonical key cannot be kept';
            }
            if (isset($f['optin']) && $f['optin'] !== 'keep_staff_names') {
                $err[] = $fp . ': optin';
            }
        }

        return $err;
    }
}
