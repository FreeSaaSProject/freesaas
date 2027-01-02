<?php
declare(strict_types=1);

/**
 * Catalog of what can be offered: every module that carries a `configurator` block, with
 * customer wording and the precomputed set of modules each pick drags along.
 *
 * `fromRows()` is pure; `current()` feeds it from modules on disk plus the cached list of
 * modules available to install.
 */
final class ConfiguratorCatalog
{
    /** @var array<string,array<string,mixed>> locale => catalog */
    private static array $cache = [];

    /** @var array<string,array<string,string>> locale => key => text */
    private static array $texts = [];

    public static function reset(): void
    {
        self::$cache = [];
        self::$texts = [];
    }

    /**
     * @return array{modules:array<string,array<string,mixed>>,closure:array<string,list<string>>,options:array<string,list<string>>}
     */
    public static function current(): array
    {
        $locale = class_exists('I18n', false) ? I18n::locale() : 'ru';
        if (isset(self::$cache[$locale])) {
            return self::$cache[$locale];
        }
        $rows = [];
        foreach (ModuleManager::all() as $id => $meta) {
            if (!is_array($meta)) {
                continue;
            }
            $row = self::rowFromManifest($meta, static fn (string $key): string => self::text($locale, $key));
            if ($row === null) {
                continue;
            }
            $row['installed'] = true;
            $row['enabled'] = !empty($meta['_enabled']);
            $rows[] = $row;
        }
        foreach (self::installableRows($locale) as $row) {
            $rows[] = $row;
        }

        return self::$cache[$locale] = self::fromRows($rows);
    }

    /**
     * @param array<string,mixed> $meta module.json
     * @param callable(string):string $text i18n key => text ('' when missing)
     * @return array<string,mixed>|null
     */
    public static function rowFromManifest(array $meta, callable $text): ?array
    {
        $block = ConfiguratorManifest::parse($meta);
        $id = (string)($meta['id'] ?? '');
        if ($block === null || $id === '' || !in_array($block['role'], ConfiguratorManifest::ROLES, true)) {
            return null;
        }
        $requires = [];
        foreach (is_array($meta['requires'] ?? null) ? $meta['requires'] : [] as $dep => $_) {
            $requires[] = (string)$dep;
        }
        $name = $text((string)($meta['name'] ?? ''));
        $title = $block['title'] !== '' ? $text($block['title']) : '';
        $catalog = is_array($meta['catalog'] ?? null) ? $meta['catalog'] : [];
        $maturity = strtolower(trim((string)($catalog['maturity'] ?? '')));

        return [
            'id' => $id,
            'role' => $block['role'],
            'of' => $block['of'],
            'group' => $block['group'],
            'area' => $block['area'],
            'num' => (int)($meta['configurator']['num'] ?? 100),
            'title' => $title !== '' ? $title : ($name !== '' ? $name : $id),
            'pitch' => $block['pitch'] !== '' ? $text($block['pitch']) : '',
            'name' => $name !== '' ? $name : $id,
            'industries' => $block['industries'],
            'only' => $block['only'],
            'maturity' => in_array($maturity, ['alpha', 'beta', 'release'], true) ? $maturity : 'beta',
            'requires' => $requires,
            'icon' => self::iconPayload($id, $meta),
            'installed' => true,
            'enabled' => false,
        ];
    }

    /**
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    private static function iconPayload(string $id, array $meta): array
    {
        if (!class_exists('ModuleIcons', false)) {
            return [];
        }
        $icon = ModuleIcons::resolve($id, $meta, (string)($meta['_dir'] ?? ''));

        return [
            'kind' => $icon['kind'],
            'wordmark' => $icon['wordmark'],
            'url' => $icon['mark_url'] !== '' ? $icon['mark_url'] : $icon['url'],
            'fallback' => $icon['fallback'],
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{modules:array<string,array<string,mixed>>,closure:array<string,list<string>>,options:array<string,list<string>>}
     */
    public static function fromRows(array $rows): array
    {
        $modules = [];
        foreach ($rows as $row) {
            $id = (string)($row['id'] ?? '');
            if ($id !== '' && !isset($modules[$id])) {
                $modules[$id] = $row;
            }
        }
        // Reading order of a customer: tiles by section, then options, then integrations by group.
        $weight = static function (array $m): array {
            $role = array_search($m['role'], ConfiguratorManifest::ROLES, true);
            $area = array_search($m['area'], ConfiguratorManifest::AREAS, true);
            $group = array_search($m['group'], ConfiguratorManifest::GROUPS, true);

            return [
                $role === false ? 99 : $role,
                $area === false ? 99 : $area,
                $group === false ? 99 : $group,
                (int)$m['num'],
                (string)$m['title'],
                (string)$m['id'],
            ];
        };
        uasort($modules, static fn (array $a, array $b): int => $weight($a) <=> $weight($b));

        $parts = [];
        $options = [];
        foreach ($modules as $id => $m) {
            $of = (string)$m['of'];
            if ($of === '' || !isset($modules[$of])) {
                continue;
            }
            if ($m['role'] === ConfiguratorManifest::ROLE_PART) {
                $parts[$of][] = $id;
            } elseif ($m['role'] === ConfiguratorManifest::ROLE_OPTION) {
                $options[$of][] = $id;
            }
        }

        $closure = [];
        foreach ($modules as $id => $m) {
            if (in_array($m['role'], [ConfiguratorManifest::ROLE_SYSTEM, ConfiguratorManifest::ROLE_HIDDEN], true)) {
                $closure[$id] = [];
                continue;
            }
            $seen = [$id => true];
            $queue = [$id];
            while ($queue !== []) {
                $cur = array_shift($queue);
                $next = array_merge($modules[$cur]['requires'], $parts[$cur] ?? []);
                foreach ($next as $dep) {
                    if (isset($seen[$dep]) || !isset($modules[$dep])) {
                        continue;
                    }
                    $role = $modules[$dep]['role'];
                    if ($role === ConfiguratorManifest::ROLE_SYSTEM || $role === ConfiguratorManifest::ROLE_HIDDEN) {
                        continue;
                    }
                    $seen[$dep] = true;
                    $queue[] = $dep;
                }
            }
            unset($seen[$id]);
            $closure[$id] = array_keys($seen);
        }

        return ['modules' => $modules, 'closure' => $closure, 'options' => $options];
    }

    /**
     * What the public widget gets: only roles a customer decides on, no internal modules.
     *
     * @param array{modules:array<string,array<string,mixed>>,closure:array<string,list<string>>,options:array<string,list<string>>} $catalog
     * @return list<array<string,mixed>>
     */
    public static function publicItems(array $catalog): array
    {
        $out = [];
        foreach ($catalog['modules'] as $id => $m) {
            if (!in_array($m['role'], ConfiguratorManifest::VISIBLE, true)) {
                continue;
            }
            $needs = [];
            foreach ($catalog['closure'][$id] ?? [] as $dep) {
                if (in_array($catalog['modules'][$dep]['role'], ConfiguratorManifest::VISIBLE, true)) {
                    $needs[] = $dep;
                }
            }
            $out[] = [
                'id' => $id,
                'role' => $m['role'],
                'of' => $m['of'],
                'group' => $m['group'],
                'area' => $m['area'],
                'title' => $m['title'],
                'pitch' => $m['pitch'],
                'only' => $m['only'],
                'preset' => (object)$m['industries'],
                'needs' => $needs,
                'maturity' => $m['maturity'],
                'icon' => is_array($m['icon'] ?? null) ? $m['icon'] : [],
            ];
        }

        return $out;
    }

    public static function text(string $locale, string $key): string
    {
        if ($key === '' || !class_exists('I18n', false)) {
            return '';
        }
        foreach (array_unique([$locale, 'en', 'ru']) as $loc) {
            if (!isset(self::$texts[$loc])) {
                self::$texts[$loc] = I18n::collectCatalogKeys($loc);
            }
            $v = (string)(self::$texts[$loc][$key] ?? '');
            if ($v !== '') {
                return $v;
            }
        }

        return '';
    }

    /**
     * Modules not on disk yet: taken from the cached update catalog only (a public page must
     * never wait for a network call), so the list can lag behind by up to one update check.
     *
     * @return list<array<string,mixed>>
     */
    private static function installableRows(string $locale): array
    {
        if (!class_exists('UpdateFs', false) || !class_exists('UpdateConfig', false)) {
            return [];
        }
        try {
            $state = UpdateFs::readState();
            $private = array_fill_keys(UpdateConfig::privateModuleIds(), true);
        } catch (Throwable $e) {
            return [];
        }
        $cached = is_array($state['remote_catalog']['modules'] ?? null) ? $state['remote_catalog']['modules'] : [];
        $pick = static function ($v) use ($locale): string {
            if (!is_array($v)) {
                return '';
            }
            foreach ([$locale, 'en', 'ru'] as $loc) {
                $s = trim((string)($v[$loc] ?? ''));
                if ($s !== '') {
                    return $s;
                }
            }

            return '';
        };
        $out = [];
        foreach ($cached as $row) {
            $id = is_array($row) ? (string)($row['id'] ?? '') : '';
            $block = is_array($row) && is_array($row['configurator'] ?? null) ? $row['configurator'] : null;
            if ($id === '' || $block === null || isset($private[$id]) || ModuleManager::get($id) !== null) {
                continue;
            }
            $parsed = ConfiguratorManifest::parse(['configurator' => ['title' => '', 'pitch' => ''] + $block]);
            if ($parsed === null || !in_array($parsed['role'], ConfiguratorManifest::ROLES, true)) {
                continue;
            }
            $name = $pick($row['name'] ?? null);
            $title = $pick($block['title'] ?? null);
            $pitch = $pick($block['pitch'] ?? null);
            $shard = self::shardRow($id);
            if (is_array($shard)) {
                $shardBlock = is_array($shard['configurator'] ?? null) ? $shard['configurator'] : [];
                $shardTitle = $pick($shardBlock['title'] ?? null);
                $shardPitch = $pick($shardBlock['pitch'] ?? null);
                if ($shardTitle !== '') {
                    $title = $shardTitle;
                }
                if ($shardPitch !== '') {
                    $pitch = $shardPitch;
                }
            }
            $out[] = [
                'id' => $id,
                'role' => $parsed['role'],
                'of' => $parsed['of'],
                'group' => $parsed['group'],
                'area' => $parsed['area'],
                'num' => (int)($block['num'] ?? 100),
                'title' => $title !== '' ? $title : ($name !== '' ? $name : $id),
                'pitch' => $pitch,
                'name' => $name !== '' ? $name : $id,
                'industries' => $parsed['industries'],
                'only' => $parsed['only'],
                'maturity' => (string)($row['maturity'] ?? 'beta'),
                'requires' => array_map('strval', array_keys(is_array($row['requires'] ?? null) ? $row['requires'] : [])),
                'icon' => self::installableIcon($id, is_array($row['icon'] ?? null) ? $row['icon'] : []),
                'installed' => false,
                'enabled' => false,
            ];
        }

        return $out;
    }

    /**
     * Uninstalled modules have no files under modules/<id>/. The widget gets a
     * same-origin URL; ConfiguratorIcons serves a local copy or a cached download.
     *
     * @param array<string,mixed> $icon
     * @return array<string,mixed>
     */
    private static function installableIcon(string $id, array $icon): array
    {
        if ($icon === []) {
            return [];
        }
        $kind = (string)($icon['kind'] ?? 'glyph');
        $wordmark = !empty($icon['wordmark']);
        $rel = trim((string)($wordmark ? ($icon['mark'] ?? '') : ($icon['file'] ?? '')));
        if ($rel === '') {
            $rel = trim((string)($icon['file'] ?? $icon['mark'] ?? ''));
        }
        $file = basename(str_replace('\\', '/', $rel));
        if ($file === '' || $file === '.' || $file === '..') {
            $file = $wordmark ? 'mark.svg' : 'icon.svg';
        }
        $url = class_exists('ConfiguratorIcons', false)
            ? ConfiguratorIcons::widgetUrl($id, $file)
            : '';

        return [
            'kind' => $kind !== '' ? $kind : 'glyph',
            'wordmark' => $wordmark,
            'url' => $url,
            'fallback' => strtoupper(substr($id, 0, 1)),
        ];
    }

    /**
     * On-disk catalog shard for a module. Overlay ships these texts with the code,
     * so customer wording can refresh before the cached update catalog does.
     *
     * @return array<string,mixed>|null
     */
    private static function shardRow(string $id): ?array
    {
        static $rows = null;
        if ($rows === null) {
            $rows = [];
            foreach (glob(base_path('catalog/*.json')) ?: [] as $path) {
                $data = json_decode((string)file_get_contents($path), true);
                if (!is_array($data) || !is_array($data['modules'] ?? null)) {
                    continue;
                }
                foreach ($data['modules'] as $row) {
                    $sid = is_array($row) ? (string)($row['id'] ?? '') : '';
                    if ($sid !== '') {
                        $rows[$sid] = $row;
                    }
                }
            }
        }

        return $rows[$id] ?? null;
    }
}
