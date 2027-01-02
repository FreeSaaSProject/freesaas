#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Module icon guard (filesystem only, no DB):
 *   every modules/<id>/module.json declares icon {kind,file,...};
 *   files exist under assets/catalog/; brand icons have source;
 *   extra brands have i18n names in ru+en+zh;
 *   glyph icons are unique per module; wordmark icons ship a separate square mark;
 *   every non-settings menu item has a known menu[].glyph, unique within its group.
 *
 * Usage: php bin/check-module-icons.php
 * Exit: 0 ok, 1 fail
 */
$root = dirname(__DIR__);
if (!function_exists('base_path')) {
    function base_path(string $rel = ''): string
    {
        global $root;
        return $root . ($rel !== '' ? '/' . ltrim($rel, '/') : '');
    }
}
require_once $root . '/app/ModuleIcons.php';

$private = ['fp_berd' => true, 'likespa' => true];
$privateEnv = getenv('PRIVATE_MODULES');
if (is_string($privateEnv)) {
    foreach (explode(',', $privateEnv) as $p) {
        $p = trim($p);
        if ($p !== '' && preg_match('/^[a-z][a-z0-9_]*$/', $p)) {
            $private[$p] = true;
        }
    }
}

$errors = [];
$n = 0;
$glyphs = [];
$railSeen = [];
if (!ModuleIcons::hasRailGlyph(ModuleIcons::RAIL_SETTINGS_GLYPH)) {
    $errors[] = 'rail sprite missing or incomplete: modules/core/' . ModuleIcons::RAIL_SPRITE;
}
foreach (glob($root . '/modules/*/module.json') ?: [] as $path) {
    $meta = json_decode((string)file_get_contents($path), true);
    if (!is_array($meta) || empty($meta['id'])) {
        continue;
    }
    $id = (string)$meta['id'];
    if (isset($private[$id])) {
        continue;
    }
    $n++;
    $dir = dirname($path);
    foreach (ModuleIcons::validate($id, $meta, $dir) as $err) {
        $errors[] = $id . ': ' . $err;
    }
    $icon = ModuleIcons::parse($meta);
    if ($icon === null) {
        continue;
    }
    if ($icon['kind'] === 'glyph' && is_file($dir . '/' . $icon['file'])) {
        $hash = (string)md5_file($dir . '/' . $icon['file']);
        if (isset($glyphs[$hash])) {
            $errors[] = $id . ': glyph duplicates ' . $glyphs[$hash];
        }
        $glyphs[$hash] = $id;
    }
    foreach (is_array($meta['menu'] ?? null) ? $meta['menu'] : [] as $row) {
        $menuPath = (string)($row['path'] ?? '');
        $kind = strtolower(trim((string)($row['kind'] ?? '')));
        if (!in_array($kind, ['work', 'crud', 'settings'], true)) {
            $pathOnly = rtrim((string)parse_url($menuPath, PHP_URL_PATH), '/') ?: '/';
            $kind = ($pathOnly === '/settings' || preg_match('#^/[^/]+/(settings|prefs)$#', $pathOnly)
                || preg_match('#\.(menu\.)?(settings|prefs)$#', strtolower((string)($row['title'] ?? '')))) ? 'settings' : 'work';
        }
        if ($kind === 'settings') {
            continue;
        }
        $glyph = (string)($row['glyph'] ?? '');
        if (!ModuleIcons::hasRailGlyph($glyph)) {
            $errors[] = "{$id}: menu {$menuPath} needs a known glyph (got '{$glyph}')";
            continue;
        }
        // Brand marks replace the glyph on the module's only item, so they may share one.
        if ($icon['kind'] === 'brand') {
            continue;
        }
        $slot = (string)($row['group'] ?? $id) . ' ' . $glyph;
        if (isset($railSeen[$slot])) {
            $errors[] = "{$id}: menu {$menuPath} repeats glyph '{$glyph}' of {$railSeen[$slot]}";
        }
        $railSeen[$slot] = $menuPath;
    }
    foreach (array_merge([$icon], $icon['brands']) as $row) {
        if ($row['wordmark'] && ($row['mark'] === '' || $row['mark'] === $row['file'])) {
            $errors[] = $id . ': wordmark icon needs a separate square mark';
        }
    }
}

if ($errors !== []) {
    fwrite(STDERR, "check-module-icons: " . count($errors) . " error(s)\n");
    foreach ($errors as $err) {
        fwrite(STDERR, '  ' . $err . "\n");
    }
    exit(1);
}

echo "check-module-icons: {$n} modules ok\n";
exit(0);
