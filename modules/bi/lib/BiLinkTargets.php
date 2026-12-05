<?php
declare(strict_types=1);

/**
 * Allowlisted outbound deep-links from BI sections into product list screens.
 * Owner modules contribute via EventBus bi.link_targets — recipes never invent free-form URLs.
 */
final class BiLinkTargets
{
    /** @var list<array<string,mixed>>|null */
    private static $cache = null;

    /** guest | staff | agent — guest never gets links; agent skips Auth::can */
    private static string $context = 'staff';

    public static function flush(): void
    {
        self::$cache = null;
    }

    /**
     * @param string $context guest|staff|agent
     */
    public static function setContext(string $context): void
    {
        $context = strtolower(trim($context));
        if (!in_array($context, ['guest', 'staff', 'agent'], true)) {
            $context = 'staff';
        }
        self::$context = $context;
    }

    public static function context(): string
    {
        return self::$context;
    }

    /**
     * Infer context when callers forgot to set it (guest share / agent token / staff session).
     */
    public static function autoContext(): void
    {
        if (self::$context === 'guest') {
            return;
        }
        if (class_exists('Auth', false) && Auth::check()) {
            self::$context = 'staff';
            return;
        }
        if (class_exists('AgentAuth', false) && AgentAuth::providedToken() !== '') {
            self::$context = 'agent';
            return;
        }
        // CLI / in-process without session → agent-like (module gate only)
        if (PHP_SAPI === 'cli') {
            self::$context = 'agent';
            return;
        }
        self::$context = 'staff';
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $payload = EventBus::emit('bi.link_targets', ['targets' => []]);
        $list = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
        $byId = [];
        $order = [];
        foreach ($list as $t) {
            if (!is_array($t)) {
                continue;
            }
            $id = trim((string)($t['id'] ?? ''));
            if ($id === '' || !preg_match('/^[a-z][a-z0-9_.]*$/', $id)) {
                continue;
            }
            $norm = self::normalize($t);
            if ($norm === null) {
                continue;
            }
            if (!isset($byId[$id])) {
                $order[] = $id;
            }
            $byId[$id] = $norm;
        }
        $out = [];
        foreach ($order as $id) {
            $out[] = $byId[$id];
        }
        self::$cache = $out;
        return self::$cache;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function get(string $id): ?array
    {
        $id = trim($id);
        foreach (self::all() as $t) {
            if ((string)($t['id'] ?? '') === $id) {
                return $t;
            }
        }
        return null;
    }

    /**
     * Compact legend rows for agents (availability for current viewer).
     *
     * @return list<array<string,mixed>>
     */
    public static function legend(): array
    {
        self::autoContext();
        $out = [];
        foreach (self::all() as $t) {
            $row = $t;
            $row['available'] = self::isAccessible($t);
            $row['label_resolved'] = self::labelOf($t);
            $out[] = $row;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $target
     */
    public static function isAccessible(array $target): bool
    {
        if (self::$context === 'guest') {
            return false;
        }
        $module = (string)($target['module'] ?? '');
        if ($module === '' || !ModuleManager::isEnabled($module)) {
            return false;
        }
        if (self::$context === 'agent') {
            return true;
        }
        $perm = (string)($target['permission'] ?? '');
        if ($perm === '') {
            return class_exists('Auth', false) && Auth::check();
        }
        return class_exists('Auth', false) && Auth::can($perm);
    }

    /**
     * Resolve a recipe link spec into href + label, or null when blocked / invalid at runtime.
     *
     * @param mixed $spec
     * @param array<string,mixed> $params run params
     * @param array<string,mixed>|null $row frame row for {"field":…}
     * @return array{href:string,label:string,target:string}|null
     */
    public static function resolve($spec, array $params, ?array $row = null): ?array
    {
        self::autoContext();
        if (!is_array($spec)) {
            return null;
        }
        $targetId = trim((string)($spec['target'] ?? ''));
        if ($targetId === '') {
            return null;
        }
        $target = self::get($targetId);
        if ($target === null || !self::isAccessible($target)) {
            return null;
        }
        $path = (string)($target['path'] ?? '');
        if ($path === '' || $path[0] !== '/') {
            return null;
        }

        $paramDefs = is_array($target['params'] ?? null) ? $target['params'] : [];
        $query = [];
        $specParams = is_array($spec['params'] ?? null) ? $spec['params'] : [];
        foreach ($specParams as $name => $valueSpec) {
            $name = (string)$name;
            if ($name === '' || !isset($paramDefs[$name])) {
                continue;
            }
            $type = (string)($paramDefs[$name]['type'] ?? 'string');
            $raw = self::resolveValue($valueSpec, $type, $params, $row);
            if ($raw === null || $raw === '' || $raw === 0 || $raw === '0') {
                continue;
            }
            $query[$name] = $raw;
        }

        // Path placeholders e.g. /calendar/day/{date}
        if (strpos($path, '{') !== false) {
            $usedInPath = [];
            $path = preg_replace_callback(
                '/\{([a-z0-9_]+)\}/',
                static function (array $m) use (&$query, &$usedInPath, $specParams, $paramDefs, $params, $row): string {
                    $key = $m[1];
                    if (isset($query[$key])) {
                        $v = (string)$query[$key];
                        $usedInPath[$key] = true;
                        return rawurlencode($v);
                    }
                    if (isset($specParams[$key])) {
                        $type = (string)($paramDefs[$key]['type'] ?? 'string');
                        $v = self::resolveValue($specParams[$key], $type, $params, $row);
                        if ($v !== null && $v !== '' && $v !== 0 && $v !== '0') {
                            $usedInPath[$key] = true;
                            return rawurlencode((string)$v);
                        }
                    }
                    return $m[0];
                },
                $path
            ) ?? $path;
            if (strpos($path, '{') !== false) {
                return null;
            }
            foreach (array_keys($usedInPath) as $k) {
                unset($query[$k]);
            }
        }

        $href = $path;
        if ($query !== []) {
            $href .= '?' . http_build_query($query);
        }
        $label = trim((string)($spec['label'] ?? ''));
        if ($label === '') {
            $label = self::labelOf($target);
        }
        return [
            'href' => $href,
            'label' => $label,
            'target' => $targetId,
        ];
    }

    /**
     * Validate link spec against registry (recipe save / dry-run).
     *
     * @param mixed $spec
     * @param list<string> $errors
     * @param bool $allowField whether {"field":…} is allowed in this position
     */
    public static function validateSpec($spec, string $path, array &$errors, bool $allowField): void
    {
        if ($spec === null || $spec === '') {
            return;
        }
        if (!is_array($spec)) {
            $errors[] = $path . ': link must be object';
            return;
        }
        $targetId = trim((string)($spec['target'] ?? ''));
        if ($targetId === '') {
            $errors[] = $path . '.target: required';
            return;
        }
        $target = self::get($targetId);
        if ($target === null) {
            $errors[] = $path . '.target: unknown ' . $targetId;
            return;
        }
        $paramDefs = is_array($target['params'] ?? null) ? $target['params'] : [];
        $specParams = is_array($spec['params'] ?? null) ? $spec['params'] : [];
        foreach ($specParams as $name => $valueSpec) {
            $name = (string)$name;
            if (!isset($paramDefs[$name])) {
                $errors[] = $path . '.params.' . $name . ': not allowed for target';
                continue;
            }
            if (is_array($valueSpec) && isset($valueSpec['field']) && !$allowField) {
                $errors[] = $path . '.params.' . $name . ': field ref not allowed here';
            }
            if (is_array($valueSpec) && isset($valueSpec['period'])) {
                $which = strtolower(trim((string)$valueSpec['period']));
                if ($which !== 'start' && $which !== 'end') {
                    $errors[] = $path . '.params.' . $name . '.period: bad';
                }
            }
            if (is_array($valueSpec) && isset($valueSpec['param'])) {
                $pk = (string)$valueSpec['param'];
                if (!in_array($pk, ['year', 'month', 'grain', 'id_operator', 'id_admin', 'id_good', 'variant', 'dayshow'], true)) {
                    $errors[] = $path . '.params.' . $name . '.param: bad run param';
                }
            }
        }
        // Path placeholders must be provided somehow
        $pathTpl = (string)($target['path'] ?? '');
        if (preg_match_all('/\{([a-z0-9_]+)\}/', $pathTpl, $m)) {
            foreach ($m[1] as $ph) {
                if (!isset($specParams[$ph])) {
                    $errors[] = $path . '.params.' . $ph . ': required for path placeholder';
                }
            }
        }
    }

    /**
     * @param array<string,mixed> $t
     * @return array<string,mixed>|null
     */
    private static function normalize(array $t): ?array
    {
        $id = trim((string)($t['id'] ?? ''));
        $module = trim((string)($t['module'] ?? ''));
        $path = trim((string)($t['path'] ?? ''));
        if ($id === '' || $module === '' || $path === '' || $path[0] !== '/') {
            return null;
        }
        $params = [];
        foreach (is_array($t['params'] ?? null) ? $t['params'] : [] as $name => $def) {
            $name = is_string($name) ? $name : (string)($def['name'] ?? '');
            if ($name === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
                continue;
            }
            if (!is_array($def)) {
                $def = ['type' => (string)$def];
            }
            $type = strtolower(trim((string)($def['type'] ?? 'string')));
            if (!in_array($type, ['date', 'int', 'int_list', 'enum', 'string'], true)) {
                $type = 'string';
            }
            $p = ['type' => $type];
            if (isset($def['enum']) && is_array($def['enum'])) {
                $p['enum'] = array_values($def['enum']);
            }
            if (!empty($def['required'])) {
                $p['required'] = true;
            }
            $params[$name] = $p;
        }
        return [
            'id' => $id,
            'module' => $module,
            'permission' => (string)($t['permission'] ?? ''),
            'path' => $path,
            'label' => (string)($t['label'] ?? $id),
            'params' => $params,
        ];
    }

    /**
     * @param array<string,mixed> $target
     */
    private static function labelOf(array $target): string
    {
        $key = (string)($target['label'] ?? '');
        if ($key !== '' && function_exists('t') && strpos($key, '.') !== false) {
            $translated = t($key);
            if ($translated !== $key) {
                return $translated;
            }
        }
        return $key !== '' ? $key : (string)($target['id'] ?? '');
    }

    /**
     * @param mixed $valueSpec
     * @param array<string,mixed> $params
     * @param array<string,mixed>|null $row
     * @return mixed
     */
    private static function resolveValue($valueSpec, string $type, array $params, ?array $row)
    {
        if (is_array($valueSpec)) {
            if (isset($valueSpec['period'])) {
                $which = strtolower(trim((string)$valueSpec['period']));
                $bounds = ReportParams::periodBounds($params);
                $ts = $which === 'end' ? (int)$bounds['end'] : (int)$bounds['start'];
                return date('Y-m-d', $ts);
            }
            if (isset($valueSpec['param'])) {
                $pk = (string)$valueSpec['param'];
                $valueSpec = $params[$pk] ?? null;
            } elseif (isset($valueSpec['field'])) {
                $field = (string)$valueSpec['field'];
                $valueSpec = is_array($row) ? ($row[$field] ?? null) : null;
            } else {
                return null;
            }
        }

        if ($valueSpec === null || $valueSpec === '') {
            return null;
        }

        switch ($type) {
            case 'date':
                if (is_int($valueSpec) || (is_string($valueSpec) && ctype_digit($valueSpec))) {
                    $ts = (int)$valueSpec;
                    if ($ts > 100000) {
                        return date('Y-m-d', $ts);
                    }
                }
                $s = trim((string)$valueSpec);
                if (preg_match('/^\d{4}-\d{2}-\d{2}/', $s, $m)) {
                    return $m[0];
                }
                if (is_numeric($s)) {
                    $ts = (int)$s;
                    if ($ts > 100000) {
                        return date('Y-m-d', $ts);
                    }
                }
                return null;
            case 'int':
                return (int)$valueSpec;
            case 'int_list':
                if (is_array($valueSpec)) {
                    return implode(',', array_map('intval', $valueSpec));
                }
                return preg_replace('/[^0-9,]/', '', (string)$valueSpec);
            case 'enum':
            case 'string':
            default:
                return is_scalar($valueSpec) ? (string)$valueSpec : null;
        }
    }

    /**
     * Helper for owner modules registering a target in EventBus listeners.
     *
     * @param array<string,array<string,mixed>> $params
     * @return array<string,mixed>
     */
    public static function define(
        string $id,
        string $module,
        string $permission,
        string $path,
        string $label,
        array $params = []
    ): array {
        return [
            'id' => $id,
            'module' => $module,
            'permission' => $permission,
            'path' => $path,
            'label' => $label,
            'params' => $params,
        ];
    }
}
