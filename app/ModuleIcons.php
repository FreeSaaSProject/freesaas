<?php
declare(strict_types=1);

/**
 * Module catalog icons: brand lockups / marks and product glyphs.
 * Files live under modules/<id>/assets/catalog/. Rail groups show the square mark
 * (or an icon.menu_groups override); rail items show a monochrome menu[].glyph from
 * the shared sprite. menu[].icon emoji stays the fallback for modules without either.
 */
final class ModuleIcons
{
    /** Sprite of monochrome rail glyphs (Phosphor names), relative to modules/core. */
    public const RAIL_SPRITE = 'assets/vendor/phosphor/icons.svg';

    public const RAIL_SETTINGS_GLYPH = 'gear-six';

    /** @var array<string,true>|null */
    private static ?array $railGlyphs = null;

    /** @var array<string,string>|null */
    private static ?array $railGroupTiles = null;

    /** @var array<string,array<string,mixed>> */
    private static array $railIcons = [];

    public const KINDS = ['brand', 'glyph'];

    /** @var list<string> */
    public const EXTENSIONS = ['svg', 'png', 'webp'];

    /**
     * Declared icon block, or null when missing/invalid shape.
     *
     * @param array<string,mixed> $meta
     * @return array<string,mixed>|null
     */
    public static function parse(array $meta): ?array
    {
        $raw = $meta['icon'] ?? null;
        if (!is_array($raw)) {
            return null;
        }
        $kind = strtolower(trim((string)($raw['kind'] ?? '')));
        if (!in_array($kind, self::KINDS, true)) {
            return null;
        }
        $file = self::safeRel((string)($raw['file'] ?? ''));
        if ($file === '') {
            return null;
        }
        $mark = self::safeRel((string)($raw['mark'] ?? ''));
        $brands = [];
        foreach (is_array($raw['brands'] ?? null) ? $raw['brands'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $bid = strtolower(trim((string)($row['id'] ?? '')));
            $bfile = self::safeRel((string)($row['file'] ?? ''));
            if ($bid === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $bid) || $bfile === '') {
                continue;
            }
            $bmark = self::safeRel((string)($row['mark'] ?? ''));
            $brands[] = [
                'id' => $bid,
                'file' => $bfile,
                'mark' => $bmark,
                'wordmark' => !empty($row['wordmark']),
                'name' => trim((string)($row['name'] ?? '')),
                'source' => trim((string)($row['source'] ?? '')),
            ];
        }

        return [
            'kind' => $kind,
            'wordmark' => !empty($raw['wordmark']),
            'file' => $file,
            'mark' => $mark,
            'source' => trim((string)($raw['source'] ?? '')),
            'brands' => $brands,
        ];
    }

    /**
     * Resolved URLs for UI. Missing files fall back to a letter tile (url empty).
     *
     * @param array<string,mixed> $meta
     * @return array{
     *   kind:string,
     *   wordmark:bool,
     *   url:string,
     *   mark_url:string,
     *   file:string,
     *   mark:string,
     *   source:string,
     *   fallback:string,
     *   brands:list<array{id:string,wordmark:bool,url:string,mark_url:string,file:string,mark:string,name:array{en:string,ru:string},source:string}>
     * }
     */
    public static function resolve(string $id, array $meta, string $dir = ''): array
    {
        if ($dir === '') {
            $dir = (string)($meta['_dir'] ?? '');
        }
        if ($dir === '') {
            $dir = base_path('modules/' . $id);
        }
        $parsed = self::parse($meta);
        $letter = self::fallbackLetter($id, $meta);
        if ($parsed === null) {
            return [
                'kind' => 'glyph',
                'wordmark' => false,
                'url' => '',
                'mark_url' => '',
                'file' => '',
                'mark' => '',
                'source' => '',
                'fallback' => $letter,
                'brands' => [],
            ];
        }
        $url = self::fileUrl($id, $dir, $parsed['file']);
        $markFile = $parsed['mark'] !== '' ? $parsed['mark'] : $parsed['file'];
        $markUrl = self::fileUrl($id, $dir, $markFile);
        $brands = [];
        foreach ($parsed['brands'] as $brand) {
            $bUrl = self::fileUrl($id, $dir, $brand['file']);
            $bMarkFile = $brand['mark'] !== '' ? $brand['mark'] : $brand['file'];
            $brands[] = [
                'id' => $brand['id'],
                'wordmark' => $brand['wordmark'],
                'url' => $bUrl,
                'mark_url' => self::fileUrl($id, $dir, $bMarkFile),
                'file' => $brand['file'],
                'mark' => $brand['mark'],
                'name' => self::brandName($brand['name']),
                'source' => $brand['source'],
            ];
        }

        return [
            'kind' => $parsed['kind'],
            'wordmark' => $parsed['wordmark'],
            'url' => $url,
            'mark_url' => $markUrl,
            'file' => $parsed['file'],
            'mark' => $parsed['mark'],
            'source' => $parsed['source'],
            'fallback' => $letter,
            'brands' => $brands,
        ];
    }

    /**
     * Square catalog / hub tile. Every admin surface prints the name next to it,
     * so the tile always shows the square mark; wide lockups are for showcases.
     *
     * @param array<string,mixed> $icon resolved icon or one of its brands[] (or empty)
     */
    public static function html(array $icon, string $label, string $size = 'md'): string
    {
        $url = (string)($icon['mark_url'] ?? '');
        if ($url === '') {
            $url = (string)($icon['url'] ?? '');
        }
        $size = (string)preg_replace('/[^a-z]/', '', $size);
        $px = ['sm' => 22, 'md' => 40, 'lg' => 56][$size] ?? 40;
        if ($url !== '') {
            $img = '<img class="mod-icon__img" src="' . e($url) . '" alt="" width="' . $px . '" height="' . $px . '" loading="lazy" decoding="async">';
        } else {
            $fallback = (string)($icon['fallback'] ?? '');
            if ($fallback === '') {
                $fallback = mb_strtoupper(mb_substr($label !== '' ? $label : '?', 0, 1, 'UTF-8'), 'UTF-8');
            }
            $img = '<span class="mod-icon__letter">' . e($fallback) . '</span>';
        }

        return '<span class="mod-icon mod-icon--' . e($size) . '" aria-hidden="true">' . $img . '</span>';
    }

    /**
     * Tile for a rail group: icon.menu_groups override, else the mark of the module
     * that owns `<id>.menu.group`. '' keeps the registered emoji.
     *
     * @param list<array<string,mixed>> $items visible items of the group
     */
    public static function railMarkForGroup(string $groupKey, array $items = []): string
    {
        $groupKey = trim($groupKey);
        if ($groupKey === '' || !class_exists('ModuleManager', false)) {
            return '';
        }
        $tiles = self::railGroupTiles();
        if (isset($tiles[$groupKey])) {
            return $tiles[$groupKey];
        }
        if (preg_match('/^([a-z][a-z0-9_]*)\.menu\.group$/', $groupKey, $m)) {
            $owner = $m[1];
        } elseif (preg_match('/^[a-z][a-z0-9_]*$/', $groupKey)) {
            $owner = $groupKey;
        } else {
            return '';
        }
        if (ModuleManager::get($owner) === null) {
            $modules = array_values(array_unique(array_filter(array_map(
                static fn(array $item): string => (string)($item['module'] ?? ''),
                $items
            ))));
            if (count($modules) !== 1) {
                return '';
            }
            $owner = (string)$modules[0];
        }

        return (string)(self::railIcon($owner)['mark_url'] ?? '');
    }

    /** Icon of a rail group title, or ''. */
    public static function railGroupHtml(string $tile, string $emoji): string
    {
        return $tile !== '' ? self::railTileHtml($tile, 22, true) : self::railEmojiHtml($emoji);
    }

    /**
     * Icon of a rail item: brand mark when it is the module's only item in a group
     * that shows another tile, else the monochrome glyph, else emoji.
     *
     * @param array<string,mixed> $item
     * @param list<array<string,mixed>> $items all visible items of the group
     */
    public static function railItemHtml(array $item, array $items, string $groupTile): string
    {
        $module = (string)($item['module'] ?? '');
        if ($module !== '' && ($item['kind'] ?? '') !== 'settings') {
            $icon = self::railIcon($module);
            $mark = (string)($icon['mark_url'] ?? '');
            if (($icon['kind'] ?? '') === 'brand' && $mark !== '' && $mark !== $groupTile) {
                $own = 0;
                foreach ($items as $other) {
                    if (($other['module'] ?? '') === $module && ($other['kind'] ?? '') !== 'settings') {
                        $own++;
                    }
                }
                if ($own === 1) {
                    return self::railTileHtml($mark, 18, false);
                }
            }
        }
        $glyph = (string)($item['glyph'] ?? '');
        if (self::hasRailGlyph($glyph)) {
            $href = self::fileUrl('core', base_path('modules/core'), self::RAIL_SPRITE) . '#' . $glyph;
            return '<span class="rail-icon rail-icon--glyph" aria-hidden="true"><svg width="18" height="18" fill="currentColor" focusable="false"><use href="'
                . e($href) . '"></use></svg></span>';
        }

        return self::railEmojiHtml((string)($item['icon'] ?? ''));
    }

    public static function hasRailGlyph(string $glyph): bool
    {
        if ($glyph === '') {
            return false;
        }
        if (self::$railGlyphs === null) {
            $file = base_path('modules/core/' . self::RAIL_SPRITE);
            $svg = is_file($file) ? (string)file_get_contents($file) : '';
            preg_match_all('/<symbol id="([a-z0-9-]+)"/', $svg, $m);
            self::$railGlyphs = array_fill_keys($m[1], true);
        }

        return isset(self::$railGlyphs[$glyph]);
    }

    private static function railTileHtml(string $url, int $px, bool $group): string
    {
        return '<span class="rail-icon rail-icon--tile' . ($group ? ' rail-icon--group' : '') . '" aria-hidden="true"><img src="'
            . e($url) . '" alt="" width="' . $px . '" height="' . $px . '" decoding="async"></span>';
    }

    private static function railEmojiHtml(string $emoji): string
    {
        return $emoji !== '' ? '<span class="rail-icon" aria-hidden="true">' . e($emoji) . '</span>' : '';
    }

    /** @return array<string,mixed> */
    private static function railIcon(string $moduleId): array
    {
        if (!isset(self::$railIcons[$moduleId])) {
            self::$railIcons[$moduleId] = self::forModule($moduleId);
        }

        return self::$railIcons[$moduleId];
    }

    /** @return array<string,string> group key → tile URL; core wins, then first enabled module. */
    private static function railGroupTiles(): array
    {
        if (self::$railGroupTiles !== null) {
            return self::$railGroupTiles;
        }
        self::$railGroupTiles = [];
        $all = ModuleManager::all();
        if (isset($all['core'])) {
            $all = ['core' => $all['core']] + $all;
        }
        foreach ($all as $id => $meta) {
            $map = $meta['icon']['menu_groups'] ?? null;
            if (!is_array($map) || empty($meta['_enabled'])) {
                continue;
            }
            $dir = (string)($meta['_dir'] ?? '') ?: base_path('modules/' . $id);
            foreach ($map as $key => $file) {
                if (isset(self::$railGroupTiles[(string)$key]) || !is_string($file)) {
                    continue;
                }
                $url = self::fileUrl((string)$id, $dir, self::safeRel($file));
                if ($url !== '') {
                    self::$railGroupTiles[(string)$key] = $url;
                }
            }
        }

        return self::$railGroupTiles;
    }

    /** Resolved icon of an installed module, or empty fallback. */
    public static function forModule(string $moduleId): array
    {
        $moduleId = strtolower(trim($moduleId));
        $meta = ($moduleId !== '' && class_exists('ModuleManager', false)) ? ModuleManager::get($moduleId) : null;
        if (!is_array($meta)) {
            return self::resolve($moduleId !== '' ? $moduleId : 'module', ['id' => $moduleId, 'name' => $moduleId]);
        }

        return self::resolve($moduleId, $meta, (string)($meta['_dir'] ?? ''));
    }

    /** Small hub tile: plugin module mark shown before its label. */
    public static function pluginHtml(string $moduleId, string $label, string $size = 'sm'): string
    {
        return self::html(self::forModule($moduleId), $label, $size);
    }

    public static function safeRel(string $file): string
    {
        $file = str_replace('\\', '/', trim($file));
        if ($file === '' || strpos($file, '..') !== false || strpos($file, 'assets/catalog/') !== 0) {
            return '';
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!in_array($ext, self::EXTENSIONS, true)) {
            return '';
        }
        if (!preg_match('#^assets/catalog/[A-Za-z0-9._/-]+$#', $file)) {
            return '';
        }

        return $file;
    }

    /**
     * @return list<string>
     */
    public static function validate(string $id, array $meta, string $dir): array
    {
        $errors = [];
        if (!array_key_exists('icon', $meta)) {
            $errors[] = 'icon missing';
            return $errors;
        }
        if (!is_array($meta['icon'])) {
            $errors[] = 'icon must be an object';
            return $errors;
        }
        $raw = $meta['icon'];
        $kind = strtolower(trim((string)($raw['kind'] ?? '')));
        if (!in_array($kind, self::KINDS, true)) {
            $errors[] = 'icon.kind must be brand|glyph';
        }
        $file = (string)($raw['file'] ?? '');
        if (self::safeRel($file) === '') {
            $errors[] = 'icon.file must be svg|png|webp under assets/catalog/';
        } elseif (!is_file($dir . '/' . self::safeRel($file))) {
            $errors[] = 'icon.file missing: ' . $file;
        }
        if (isset($raw['mark']) && (string)$raw['mark'] !== '') {
            $mark = (string)$raw['mark'];
            if (self::safeRel($mark) === '') {
                $errors[] = 'icon.mark must be svg|png|webp under assets/catalog/';
            } elseif (!is_file($dir . '/' . self::safeRel($mark))) {
                $errors[] = 'icon.mark missing: ' . $mark;
            }
        }
        if ($kind === 'brand' && trim((string)($raw['source'] ?? '')) === '') {
            $errors[] = 'icon.source required for brand';
        }
        if (isset($raw['menu_groups'])) {
            if (!is_array($raw['menu_groups'])) {
                $errors[] = 'icon.menu_groups must map group keys to files';
            } else {
                foreach ($raw['menu_groups'] as $key => $tile) {
                    $rel = is_string($tile) ? self::safeRel($tile) : '';
                    if ($rel === '' || !is_file($dir . '/' . $rel)) {
                        $errors[] = "icon.menu_groups.{$key} missing or invalid";
                    }
                }
            }
        }
        foreach (is_array($raw['brands'] ?? null) ? $raw['brands'] : [] as $i => $row) {
            if (!is_array($row)) {
                $errors[] = "icon.brands[{$i}] must be an object";
                continue;
            }
            $bid = strtolower(trim((string)($row['id'] ?? '')));
            if ($bid === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $bid)) {
                $errors[] = "icon.brands[{$i}].id invalid";
            }
            $bfile = (string)($row['file'] ?? '');
            if (self::safeRel($bfile) === '') {
                $errors[] = "icon.brands[{$i}].file must be under assets/catalog/";
            } elseif (!is_file($dir . '/' . self::safeRel($bfile))) {
                $errors[] = "icon.brands[{$i}].file missing: {$bfile}";
            }
            if (isset($row['mark']) && (string)$row['mark'] !== '') {
                $bmark = (string)$row['mark'];
                if (self::safeRel($bmark) === '' || !is_file($dir . '/' . self::safeRel($bmark))) {
                    $errors[] = "icon.brands[{$i}].mark missing or invalid";
                }
            }
            $name = trim((string)($row['name'] ?? ''));
            if ($name === '' || strpos($name, '.') === false) {
                $errors[] = "icon.brands[{$i}].name must be an i18n key";
            } else {
                foreach (['ru', 'en', 'zh'] as $loc) {
                    if (!self::langHas($id, $loc, $name)) {
                        $errors[] = "icon.brands[{$i}].name missing in {$loc}: {$name}";
                    }
                }
            }
            if ($kind === 'brand' && trim((string)($row['source'] ?? '')) === '') {
                $errors[] = "icon.brands[{$i}].source required";
            }
        }

        return $errors;
    }

    private static function fileUrl(string $id, string $dir, string $rel): string
    {
        if ($rel === '' || !is_file($dir . '/' . $rel)) {
            return '';
        }

        return '/modules/' . rawurlencode($id) . '/' . $rel . '?v=' . (int)@filemtime($dir . '/' . $rel);
    }

    /** @param array<string,mixed> $meta */
    private static function fallbackLetter(string $id, array $meta): string
    {
        $name = '';
        if (function_exists('t') && is_string($meta['name'] ?? null)) {
            $name = t((string)$meta['name']);
        }
        $src = $name !== '' && $name !== (string)($meta['name'] ?? '') ? $name : $id;
        if (function_exists('mb_substr')) {
            return mb_strtoupper(mb_substr($src, 0, 1, 'UTF-8'), 'UTF-8');
        }

        return strtoupper(substr($src, 0, 1));
    }

    /** @return array{en:string,ru:string,zh:string} */
    private static function brandName(string $key): array
    {
        $out = ['en' => '', 'ru' => '', 'zh' => ''];
        if ($key === '' || strpos($key, '.') === false) {
            return $out;
        }
        $moduleId = explode('.', $key, 2)[0];
        foreach (['en', 'ru', 'zh'] as $loc) {
            $path = base_path('modules/' . $moduleId . '/lang/' . $loc . '.php');
            if (!is_file($path)) {
                continue;
            }
            $map = require $path;
            if (is_array($map) && isset($map[$key]) && is_string($map[$key])) {
                $out[$loc] = $map[$key];
            }
        }

        return $out;
    }

    private static function langHas(string $moduleId, string $locale, string $key): bool
    {
        $path = base_path('modules/' . $moduleId . '/lang/' . $locale . '.php');
        if (!is_file($path)) {
            return false;
        }
        $map = require $path;
        return is_array($map) && isset($map[$key]) && is_string($map[$key]) && $map[$key] !== '';
    }
}
