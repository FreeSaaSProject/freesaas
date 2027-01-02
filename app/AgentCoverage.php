<?php
declare(strict_types=1);

/**
 * Static agent-coverage scan (no DB): does every UI route / POST action of a module keep an agent.ops entry?
 *
 * Shared by `bin/check-agent-coverage.php` (CI lock, all modules on disk) and the `advisor` module
 * (enabled modules only). Pure file reads: `modules/<id>/module.json` + `modules/<id>/pages/*.php`.
 *
 * It tells whether the *structure* is covered. Whether an outside agent can actually finish a task
 * with those ops needs a real agent run (see docs/agent-native-audit.md scenarios).
 */
final class AgentCoverage
{
    /**
     * @return array{ops:list<string>,uncovered_routes:list<string>,uncovered_actions:list<string>}
     */
    public static function scanModule(string $dir): array
    {
        $manifest = json_decode((string)@file_get_contents($dir . '/module.json'), true);
        if (!is_array($manifest)) {
            return ['ops' => [], 'uncovered_routes' => [], 'uncovered_actions' => []];
        }
        $ops = is_array($manifest['agent']['ops'] ?? null) ? $manifest['agent']['ops'] : [];
        $opIds = [];
        $opPaths = [];
        $opActions = [];
        foreach ($ops as $op) {
            if (!is_array($op)) {
                continue;
            }
            $opIds[] = (string)($op['id'] ?? '');
            $opPaths[(string)($op['path'] ?? '')] = true;
            $enum = $op['parameters']['properties']['action']['enum'] ?? [];
            foreach (is_array($enum) ? $enum : [] as $a) {
                $opActions[(string)$a] = true;
            }
            if (preg_match_all('/action=([a-z0-9_|]+)/i', (string)($op['description'] ?? ''), $m)) {
                foreach ($m[1] as $chunk) {
                    foreach (explode('|', $chunk) as $a) {
                        $opActions[$a] = true;
                    }
                }
            }
        }
        $pages = is_array($manifest['routes']['pages'] ?? null) ? $manifest['routes']['pages'] : [];
        $uncoveredRoutes = [];
        foreach ($pages as $p) {
            $p = (string)$p;
            if ($p !== '' && !isset($opPaths[$p])) {
                $uncoveredRoutes[] = $p;
            }
        }
        $actions = [];
        foreach (glob($dir . '/pages/*.php') ?: [] as $file) {
            $src = (string)file_get_contents($file);
            $patterns = [
                '/\$action\s*===\s*\'([a-z0-9_]+)\'/i',
                '/\$_POST\[\'action\'\]\s*\?\?\s*\'\'\)\s*===\s*\'([a-z0-9_]+)\'/i',
            ];
            foreach ($patterns as $re) {
                if (preg_match_all($re, $src, $m)) {
                    foreach ($m[1] as $a) {
                        $actions[$a] = true;
                    }
                }
            }
        }
        $uncoveredActions = [];
        foreach (array_keys($actions) as $a) {
            if (!isset($opActions[$a])) {
                $uncoveredActions[] = (string)$a;
            }
        }
        sort($opIds);
        sort($uncoveredRoutes);
        sort($uncoveredActions);
        return [
            'ops' => array_values(array_filter($opIds, 'strlen')),
            'uncovered_routes' => $uncoveredRoutes,
            'uncovered_actions' => $uncoveredActions,
        ];
    }

    /**
     * Scan modules/<id>/ under $root.
     *
     * @param list<string>|null $onlyIds null = every module on disk; otherwise only these ids
     * @return array<string, array{ops:list<string>,uncovered_routes:list<string>,uncovered_actions:list<string>}>
     */
    public static function scanAll(string $root, ?array $onlyIds = null): array
    {
        $only = null;
        if ($onlyIds !== null) {
            $only = array_fill_keys($onlyIds, true);
        }
        $current = [];
        foreach (glob($root . '/modules/*/module.json') ?: [] as $mf) {
            $id = basename(dirname($mf));
            if ($only !== null && !isset($only[$id])) {
                continue;
            }
            $current[$id] = self::scanModule(dirname($mf));
        }
        ksort($current);
        return $current;
    }

    public static function baselineDir(string $root): string
    {
        return $root . '/modules';
    }

    public static function baselineFile(string $root, string $id): string
    {
        return $root . '/modules/' . $id . '/agent-coverage-baseline.json';
    }

    public static function legacyBaselinePath(string $root): string
    {
        return $root . '/docs/agents/agent-coverage-baseline.json';
    }

    /**
     * Frozen gaps from modules/<id>/agent-coverage-baseline.json.
     *
     * @return array<string, array{ops?:list<string>,uncovered_routes?:list<string>,uncovered_actions?:list<string>}>
     */
    public static function baseline(string $root): array
    {
        $out = [];
        foreach (glob($root . '/modules/*/agent-coverage-baseline.json') ?: [] as $file) {
            $id = basename(dirname($file));
            if (!preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
                continue;
            }
            $raw = json_decode((string)@file_get_contents($file), true);
            if (!is_array($raw)) {
                continue;
            }
            $out[$id] = [
                'ops' => array_values(array_map('strval', is_array($raw['ops'] ?? null) ? $raw['ops'] : [])),
                'uncovered_routes' => array_values(array_map('strval', is_array($raw['uncovered_routes'] ?? null) ? $raw['uncovered_routes'] : [])),
                'uncovered_actions' => array_values(array_map('strval', is_array($raw['uncovered_actions'] ?? null) ? $raw['uncovered_actions'] : [])),
            ];
        }
        if ($out !== []) {
            ksort($out);
            return $out;
        }
        $raw = json_decode((string)@file_get_contents(self::legacyBaselinePath($root)), true);
        return is_array($raw['modules'] ?? null) ? $raw['modules'] : [];
    }

    /**
     * Write per-module baseline files. When $onlyId is set, rewrite that module only.
     *
     * @param array<string, array{ops:list<string>,uncovered_routes:list<string>,uncovered_actions:list<string>}> $modules
     */
    public static function writeBaseline(string $root, array $modules, ?string $onlyId = null): void
    {
        $legacy = self::legacyBaselinePath($root);
        $encode = static function (array $row): string {
            $payload = [
                'ops' => array_values($row['ops'] ?? []),
                'uncovered_routes' => array_values($row['uncovered_routes'] ?? []),
                'uncovered_actions' => array_values($row['uncovered_actions'] ?? []),
            ];
            return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        };
        $writeOne = static function (string $id, array $row) use ($root, $encode): void {
            $dir = $root . '/modules/' . $id;
            if (!is_dir($dir)) {
                throw new RuntimeException('cannot write baseline, missing module folder: ' . $id);
            }
            file_put_contents(self::baselineFile($root, $id), $encode($row));
        };
        if ($onlyId !== null) {
            if (!isset($modules[$onlyId])) {
                throw new InvalidArgumentException('module not in scan: ' . $onlyId);
            }
            $writeOne($onlyId, $modules[$onlyId]);
            if (is_file($legacy)) {
                @unlink($legacy);
            }
            return;
        }
        foreach ($modules as $id => $row) {
            $writeOne((string)$id, $row);
        }
        if (is_file($legacy)) {
            @unlink($legacy);
        }
    }

    /**
     * Coverage summary for the given (enabled) module ids; used by the advisor.
     *
     * @param list<string> $moduleIds
     * @return array{
     *   modules:int, ops:int, frozen_routes:int, frozen_actions:int,
     *   new_gaps:array<string,list<string>>, without_ops:list<string>,
     *   baseline:bool
     * }
     */
    public static function summary(string $root, array $moduleIds): array
    {
        $current = self::scanAll($root, $moduleIds);
        $base = self::baseline($root);
        $hasBaseline = $base !== [];
        $out = [
            'modules' => count($current),
            'ops' => 0,
            'frozen_routes' => 0,
            'frozen_actions' => 0,
            'new_gaps' => [],
            'without_ops' => [],
            'baseline' => $hasBaseline,
        ];
        foreach ($current as $id => $cur) {
            $out['ops'] += count($cur['ops']);
            if ($cur['ops'] === []) {
                $out['without_ops'][] = (string)$id;
            }
            $b = $base[$id] ?? ['uncovered_routes' => [], 'uncovered_actions' => []];
            $newRoutes = $hasBaseline
                ? array_diff($cur['uncovered_routes'], $b['uncovered_routes'] ?? [])
                : [];
            $newActions = $hasBaseline
                ? array_diff($cur['uncovered_actions'], $b['uncovered_actions'] ?? [])
                : [];
            $out['frozen_routes'] += count($cur['uncovered_routes']) - count($newRoutes);
            $out['frozen_actions'] += count($cur['uncovered_actions']) - count($newActions);
            $gaps = array_merge(array_values($newRoutes), array_values($newActions));
            if ($gaps !== []) {
                $out['new_gaps'][(string)$id] = $gaps;
            }
        }
        sort($out['without_ops']);
        return $out;
    }
}
