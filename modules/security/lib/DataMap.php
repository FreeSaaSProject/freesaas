<?php
declare(strict_types=1);

/**
 * Field-level data classification declared by the modules that own the data.
 *
 * `module.json`:
 *   "data": {
 *     "tables": { "base_clients": { "TEL": "personal", "MAIL": "personal", "*": "internal" } },
 *     "keys":   { "phone": "personal" },          // extra JSON/API key names that differ from column names
 *     "ignore": ["base_clients.COMMENT"]          // suspicious-looking columns reviewed and judged harmless
 *   }
 * Column "*" is the default class of the table. Classes: see DataClass::ALL.
 *
 * Why here and not in a core list: whoever changes a module sees its `data` section next to `tables`, and
 * the scanner works on field names, so it does not depend on the language of the content.
 */
final class DataMap
{
    /** Key names too generic to classify a value by key alone (they stay usable via fieldClass). */
    private const GENERIC_KEYS = ['id', 'name', 'title', 'type', 'status', 'code', 'text', 'value', 'comment', 'note', 'notes', 'label', 'description', 'data', 'content', 'date', 'time', 'number', 'login'];

    /** Class strength when one key is declared with different classes. */
    private const STRENGTH = [
        DataClass::SECRET => 6, DataClass::BIOMETRIC => 5, DataClass::HEALTH => 4,
        DataClass::FINANCIAL => 3, DataClass::PERSONAL => 2, DataClass::INTERNAL => 1, DataClass::PUBLIC => 0,
    ];

    /** Column names that look like personal data (English identifiers used in our schemas). */
    private const SUSPICIOUS = '/(^|_)(tel|phone|mobile|mail|email|passport|snils|inn|birth|birthday|dob|address|addr|fio|surname|lastname|firstname|patronymic|card|pan|iban|diagnos\w*|anamnes\w*|complaint\w*|allerg\w*|password|passwd|secret|token|apikey|api_key|salt|chat_id|ssn)(_|$)/i';

    /** @var array{tables:array<string,array<string,string>>,keys:array<string,string>,ignore:array<string,bool>}|null */
    private static $cache = null;

    /** @var callable|null test seam: returns id => manifest */
    private static $source = null;

    public static function reset(): void
    {
        self::$cache = null;
    }

    /** Use another manifest source (tests only); null restores ModuleManager::all(). */
    public static function useManifests(?callable $source): void
    {
        self::$source = $source;
        self::reset();
    }

    /** @return array<string,array<string,mixed>> */
    private static function manifests(): array
    {
        return self::$source !== null ? (array)(self::$source)() : ModuleManager::all();
    }

    /** @return array<string,array<string,string>> table => column(lowercase) => class */
    public static function tables(): array
    {
        return self::load()['tables'];
    }

    /** Class by key name (lowercase) for structured payloads; '' when the key says nothing. */
    public static function keyClass(string $key): string
    {
        return self::load()['keys'][strtolower($key)] ?? '';
    }

    /** @return array<string,string> */
    public static function keys(): array
    {
        return self::load()['keys'];
    }

    /**
     * Class of a stored field. Unknown fields are `internal`. Modules may refine through
     * EventBus `core.data.classify` (payload: entity, field, class).
     */
    public static function fieldClass(string $entity, string $field): string
    {
        $entity = strtolower(trim($entity));
        $field = strtolower(trim($field));
        $table = strpos($entity, 'base_') === 0 ? $entity : 'base_' . $entity;
        $t = self::load()['tables'][$table] ?? self::load()['tables'][$entity] ?? [];
        $class = $t[$field] ?? ($t['*'] ?? DataClass::INTERNAL);
        $payload = EventBus::emit('core.data.classify', ['entity' => $entity, 'field' => $field, 'class' => $class]);
        if (is_array($payload) && isset($payload['class']) && DataClass::isValid((string)$payload['class'])) {
            return (string)$payload['class'];
        }

        return $class;
    }

    /**
     * Columns of module tables whose names look like personal data but are not classified.
     *
     * @return list<array{module:string,table:string,column:string}>
     */
    public static function undeclared(?string $onlyModule = null): array
    {
        $out = [];
        $declared = self::load();
        foreach (self::manifests() as $id => $meta) {
            if ($onlyModule !== null && $id !== $onlyModule) {
                continue;
            }
            if (empty($meta['_enabled']) && $id !== 'core') {
                continue;
            }
            foreach (is_array($meta['tables'] ?? null) ? $meta['tables'] : [] as $table) {
                $table = strtolower((string)$table);
                if ($table === '' || !self::tableExists($table)) {
                    continue;
                }
                foreach (self::columns($table) as $col) {
                    $lc = strtolower($col);
                    if (preg_match(self::SUSPICIOUS, $lc) !== 1) {
                        continue;
                    }
                    if (isset($declared['tables'][$table][$lc]) || isset($declared['tables'][$table]['*'])
                        || isset($declared['ignore'][$table . '.' . $lc])
                    ) {
                        continue;
                    }
                    $out[] = ['module' => (string)$id, 'table' => $table, 'column' => $col];
                }
            }
        }

        return $out;
    }

    /**
     * Per-module summary for the Security Center.
     *
     * @return list<array{module:string,declared:int,tables:list<string>,undeclared:int}>
     */
    public static function coverage(): array
    {
        $und = [];
        foreach (self::undeclared() as $u) {
            $und[$u['module']] = ($und[$u['module']] ?? 0) + 1;
        }
        $rows = [];
        foreach (self::manifests() as $id => $meta) {
            if (empty($meta['_enabled']) && $id !== 'core') {
                continue;
            }
            $tables = is_array($meta['data']['tables'] ?? null) ? $meta['data']['tables'] : [];
            $n = 0;
            foreach ($tables as $cols) {
                $n += is_array($cols) ? count($cols) : 0;
            }
            if ($n === 0 && !isset($und[$id])) {
                continue;
            }
            $rows[] = ['module' => (string)$id, 'declared' => $n, 'tables' => array_keys($tables), 'undeclared' => $und[$id] ?? 0];
        }
        usort($rows, static fn (array $a, array $b): int => [$b['undeclared'], $a['module']] <=> [$a['undeclared'], $b['module']]);

        return $rows;
    }

    /** Problems in the `data` section of one manifest (for `module validate`). */
    public static function validateManifest(array $meta): array
    {
        $errors = [];
        $data = $meta['data'] ?? null;
        if ($data === null) {
            return $errors;
        }
        if (!is_array($data)) {
            return ['data must be an object'];
        }
        foreach (is_array($data['tables'] ?? null) ? $data['tables'] : [] as $table => $cols) {
            if (!is_array($cols) || !preg_match('/^base_[a-z0-9_]+$/i', (string)$table)) {
                $errors[] = 'data.tables keys must be base_* tables with an object of columns: ' . (string)$table;
                continue;
            }
            foreach ($cols as $col => $class) {
                if (!is_string($class) || !DataClass::isValid($class)) {
                    $errors[] = "data.tables.{$table}.{$col}: unknown class";
                }
            }
        }
        foreach (is_array($data['keys'] ?? null) ? $data['keys'] : [] as $key => $class) {
            if (!is_string($class) || !DataClass::isValid($class)) {
                $errors[] = "data.keys.{$key}: unknown class";
            }
        }
        // Reversible credentials the module stores in the DB; its repository must Secrets::openDb/protectDb them.
        foreach (is_array($data['sealed'] ?? null) ? $data['sealed'] : [] as $table => $cols) {
            if (!preg_match('/^base_[a-z0-9_]+$/i', (string)$table) || !is_array($cols) || $cols === []) {
                $errors[] = 'data.sealed keys must be base_* tables with a list of columns: ' . (string)$table;
                continue;
            }
            foreach ($cols as $col) {
                if (!is_string($col) || !preg_match('/^[A-Za-z0-9_]+$/', $col)) {
                    $errors[] = "data.sealed.{$table}: invalid column name";
                } elseif (self::declaredClass($data, (string)$table, $col) !== DataClass::SECRET) {
                    $errors[] = "data.sealed.{$table}.{$col}: must also be classified \"secret\" in data.tables";
                }
            }
        }
        if (array_key_exists('journal', $data)) {
            if (!is_array($data['journal'])) {
                $errors[] = 'data.journal must be a list of base_* tables';
            } else {
                foreach ($data['journal'] as $table) {
                    if (!is_string($table) || !preg_match('/^base_[a-z0-9_]+$/i', $table)) {
                        $errors[] = 'data.journal: invalid table ' . (is_string($table) ? $table : gettype($table));
                    }
                }
            }
        }

        return $errors;
    }

    /** Class declared for table.column in one manifest's `data.tables` (exact column, else "*"). */
    private static function declaredClass(array $data, string $table, string $column): string
    {
        foreach (is_array($data['tables'] ?? null) ? $data['tables'] : [] as $t => $cols) {
            if (strcasecmp((string)$t, $table) !== 0 || !is_array($cols)) {
                continue;
            }
            foreach ($cols as $c => $class) {
                if (strcasecmp((string)$c, $column) === 0 && is_string($class)) {
                    return $class;
                }
            }
            return is_string($cols['*'] ?? null) ? (string)$cols['*'] : '';
        }
        return '';
    }

    /** @return array{tables:array<string,array<string,string>>,keys:array<string,string>,ignore:array<string,bool>} */
    private static function load(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $tables = [];
        $keys = [];
        $ignore = [];
        $consider = static function (string $key, string $class) use (&$keys): void {
            if ($class === DataClass::INTERNAL || $class === DataClass::PUBLIC || in_array($key, self::GENERIC_KEYS, true) || $key === '*') {
                return;
            }
            if (!isset($keys[$key]) || self::STRENGTH[$class] > self::STRENGTH[$keys[$key]]) {
                $keys[$key] = $class;
            }
        };
        foreach (self::manifests() as $id => $meta) {
            if (empty($meta['_enabled']) && $id !== 'core') {
                continue;
            }
            $data = $meta['data'] ?? null;
            if (!is_array($data)) {
                continue;
            }
            foreach (is_array($data['tables'] ?? null) ? $data['tables'] : [] as $table => $cols) {
                if (!is_array($cols)) {
                    continue;
                }
                foreach ($cols as $col => $class) {
                    if (!is_string($class) || !DataClass::isValid($class)) {
                        continue;
                    }
                    $lc = strtolower((string)$col);
                    $tables[strtolower((string)$table)][$lc] = $class;
                    $consider($lc, $class);
                }
            }
            foreach (is_array($data['keys'] ?? null) ? $data['keys'] : [] as $key => $class) {
                if (is_string($class) && DataClass::isValid($class)) {
                    $consider(strtolower((string)$key), $class);
                }
            }
            foreach (is_array($data['ignore'] ?? null) ? $data['ignore'] : [] as $ref) {
                if (is_string($ref) && strpos($ref, '.') !== false) {
                    $ignore[strtolower($ref)] = true;
                }
            }
        }
        self::$cache = ['tables' => $tables, 'keys' => $keys, 'ignore' => $ignore];

        return self::$cache;
    }

    private static function tableExists(string $table): bool
    {
        try {
            return Database::tableExists($table);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @return list<string> */
    private static function columns(string $table): array
    {
        try {
            $st = Database::pdo()->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $st->execute([$table]);

            return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } catch (Throwable $e) {
            return [];
        }
    }
}
