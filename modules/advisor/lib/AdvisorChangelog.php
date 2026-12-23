<?php
declare(strict_types=1);

/**
 * Improvements journal built from code only (no tables, no cron):
 *  1. `majorChanges[]` in module.json of enabled modules (id, version, date YYYY-MM-DD, title, benefit i18n keys,
 *     optional path / area); an entry without a valid date is skipped (module validate warns).
 *  2. "New module" entries from base_modules.installed_at (set when the module code first appeared on this
 *     instance, not when it was switched on). The initial install batch is skipped.
 * Section = module catalog category mapped to AREAS, overridable per entry with `area`.
 */
final class AdvisorChangelog
{
    /** @var list<string> */
    public const AREAS = ['sales', 'clients', 'finance', 'team', 'platform', 'analytics'];

    /** @var array<string,string> catalog category => area */
    private const CATEGORY_AREA = [
        'crm' => 'sales',
        'booking' => 'sales',
        'communications' => 'clients',
        'site' => 'clients',
        'wellness' => 'clients',
        'finance' => 'finance',
        'accounting' => 'finance',
        'banks' => 'finance',
        'warehouse' => 'finance',
        'team' => 'team',
        'audio' => 'analytics',
        'platform' => 'platform',
        'integrations' => 'platform',
        'dictionaries' => 'platform',
    ];

    /** Modules installed within this many seconds of the first one belong to the initial install. */
    private const INITIAL_BATCH_SEC = 86400;

    public static function areaOf(array $meta, string $override = ''): string
    {
        if (in_array($override, self::AREAS, true)) {
            return $override;
        }
        $cats = is_array($meta['catalog']['categories'] ?? null) ? $meta['catalog']['categories'] : [];
        foreach ($cats as $c) {
            if (isset(self::CATEGORY_AREA[(string)$c])) {
                return self::CATEGORY_AREA[(string)$c];
            }
        }
        return 'platform';
    }

    /** YYYY-MM-DD → noon timestamp (stable across timezones), or 0 when invalid. */
    public static function parseDate(string $ymd): int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return 0;
        }
        return (int)mktime(12, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /**
     * @return list<array<string,mixed>> entries: module, module_name, id, kind, version, ts, area, title, benefit, path
     */
    public static function entries(): array
    {
        $out = [];
        foreach (ModuleManager::all() as $moduleId => $meta) {
            $moduleId = (string)$moduleId;
            if (!ModuleManager::isEnabled($moduleId) || !is_array($meta['majorChanges'] ?? null)) {
                continue;
            }
            $name = self::moduleName($moduleId, $meta);
            foreach ($meta['majorChanges'] as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $id = trim((string)($c['id'] ?? ''));
                $title = trim((string)($c['title'] ?? ''));
                $ts = self::parseDate(trim((string)($c['date'] ?? '')));
                if ($id === '' || strlen($id) > 120 || $title === '' || $ts === 0) {
                    continue;
                }
                $out[] = [
                    'module' => $moduleId,
                    'module_name' => $name,
                    'id' => $id,
                    'kind' => 'declared',
                    'version' => mb_substr(trim((string)($c['version'] ?? '')), 0, 32),
                    'ts' => $ts,
                    'area' => self::areaOf($meta, trim((string)($c['area'] ?? ''))),
                    'title' => t($title),
                    'benefit' => ($c['benefit'] ?? '') !== '' ? t((string)$c['benefit']) : '',
                    'path' => AdvisorItems::safePath($c['path'] ?? ''),
                ];
            }
        }
        return array_merge($out, self::newModules());
    }

    /** @return list<array<string,mixed>> */
    private static function newModules(): array
    {
        $out = [];
        try {
            if (!Database::tableExists('base_modules')) {
                return [];
            }
            $rows = Database::pdo()->query('SELECT id, installed_at FROM base_modules WHERE installed_at > 0');
            $installed = [];
            foreach ($rows ? ($rows->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $r) {
                $installed[(string)$r['id']] = (int)$r['installed_at'];
            }
        } catch (Throwable $e) {
            return [];
        }
        if ($installed === []) {
            return [];
        }
        $floor = min($installed) + self::INITIAL_BATCH_SEC;
        foreach ($installed as $id => $ts) {
            $meta = ModuleManager::get($id);
            if ($id === 'core' || $ts < $floor || $meta === null || !ModuleManager::isEnabled($id)) {
                continue;
            }
            $desc = (string)($meta['description'] ?? '');
            $menu = is_array($meta['menu'][0] ?? null) ? (string)($meta['menu'][0]['path'] ?? '') : '';
            $name = self::moduleName($id, $meta);
            $out[] = [
                'module' => $id,
                'module_name' => $name,
                'id' => 'module-added',
                'kind' => 'module',
                'version' => (string)($meta['version'] ?? ''),
                'ts' => $ts,
                'area' => self::areaOf($meta),
                'title' => t('advisor.changes.new_module', ['name' => $name]),
                'benefit' => $desc !== '' ? t($desc) : '',
                'path' => AdvisorItems::safePath($menu),
            ];
        }
        return $out;
    }

    /** @param array<string,mixed> $meta */
    private static function moduleName(string $moduleId, array $meta): string
    {
        $key = (string)($meta['name'] ?? $moduleId);
        return t($key);
    }

    /**
     * Period filter: 7 | 30 | month | all | custom (from/to as YYYY-MM-DD).
     *
     * @return array{from:int,to:int,period:string,label_from:string,label_to:string}
     */
    public static function period(string $period, string $from = '', string $to = ''): array
    {
        $today = (int)strtotime('today');
        $end = $today + 86399;
        $f = self::parseDate($from);
        $t = self::parseDate($to);
        if ($f > 0 && $t > 0) {
            $a = (int)strtotime(date('Y-m-d', min($f, $t)) . ' 00:00:00');
            $b = (int)strtotime(date('Y-m-d', max($f, $t)) . ' 23:59:59');
            return ['from' => $a, 'to' => $b, 'period' => 'custom', 'label_from' => date('Y-m-d', $a), 'label_to' => date('Y-m-d', $b)];
        }
        switch ($period) {
            case '7':
                $a = $today - 6 * 86400;
                break;
            case 'month':
                $a = (int)strtotime(date('Y-m-01 00:00:00'));
                break;
            case 'all':
                return ['from' => 0, 'to' => $end, 'period' => 'all', 'label_from' => '', 'label_to' => date('Y-m-d', $end)];
            default:
                $period = '30';
                $a = $today - 29 * 86400;
        }
        return ['from' => $a, 'to' => $end, 'period' => $period, 'label_from' => date('Y-m-d', $a), 'label_to' => date('Y-m-d', $end)];
    }

    /**
     * Entries inside the period, newest first, plus section counts (ignoring the selected section).
     *
     * @return array{items:list<array<string,mixed>>,counts:array<string,int>,total:int}
     */
    public static function journal(int $from, int $to, string $area = ''): array
    {
        $inPeriod = [];
        $counts = [];
        foreach (self::entries() as $e) {
            if ($e['ts'] < $from || $e['ts'] > $to) {
                continue;
            }
            $inPeriod[] = $e;
            $counts[$e['area']] = ($counts[$e['area']] ?? 0) + 1;
        }
        $items = $area === '' ? $inPeriod : array_values(array_filter($inPeriod, static function (array $e) use ($area): bool {
            return $e['area'] === $area;
        }));
        usort($items, static function (array $a, array $b): int {
            return ($b['ts'] <=> $a['ts']) ?: version_compare((string)$b['version'], (string)$a['version'])
                ?: strcmp((string)$a['module'], (string)$b['module']);
        });
        $ordered = [];
        foreach (self::AREAS as $a) {
            if (isset($counts[$a])) {
                $ordered[$a] = $counts[$a];
            }
        }
        return ['items' => $items, 'counts' => $ordered, 'total' => count($inPeriod)];
    }
}
