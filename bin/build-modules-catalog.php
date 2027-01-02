#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Build modules-catalog.json for remote install discovery (UpdateEngine).
 *
 * Usage:
 *   php bin/build-modules-catalog.php
 *   PRIVATE_MODULES=secretpack php bin/build-modules-catalog.php
 *   php bin/build-modules-catalog.php --out=dist/freesaas-catalog.json
 *
 * Writes repo-root modules-catalog.json by default (Contents API path).
 * Default private denylist: instance packs gitignored from the monorepo (fp_berd, likespa).
 * Extra via PRIVATE_MODULES=id1,id2. Themes stay out of modules/ entirely.
 */

$root = dirname(__DIR__);
$privateEnv = getenv('PRIVATE_MODULES');
$privateList = is_string($privateEnv) ? $privateEnv : '';
$private = ['fp_berd' => true, 'likespa' => true];
foreach (explode(',', $privateList) as $p) {
    $p = trim($p);
    if ($p !== '' && preg_match('/^[a-z][a-z0-9_]*$/', $p)) {
        $private[$p] = true;
    }
}

$outPath = $root . '/modules-catalog.json';
foreach ($argv as $i => $arg) {
    if ($i === 0) {
        continue;
    }
    if (strpos($arg, '--out=') === 0) {
        $outPath = substr($arg, strlen('--out='));
        if ($outPath !== '' && $outPath[0] !== '/') {
            $outPath = $root . '/' . $outPath;
        }
    }
}

$langCache = ['en' => [], 'ru' => [], 'zh' => []];
$loadLang = static function (string $modId, string $locale) use ($root, &$langCache): array {
    $key = $modId . ':' . $locale;
    if (isset($langCache[$locale][$modId])) {
        return $langCache[$locale][$modId];
    }
    $path = $root . '/modules/' . $modId . '/lang/' . $locale . '.php';
    $map = [];
    if (is_file($path)) {
        $data = require $path;
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $map[$k] = $v;
                }
            }
        }
    }
    $langCache[$locale][$modId] = $map;
    return $map;
};

$bilocale = static function (string $modId, string $key) use ($loadLang): array {
    if ($key === '') {
        return ['en' => '', 'ru' => ''];
    }
    $en = $loadLang($modId, 'en');
    $ru = $loadLang($modId, 'ru');
    return [
        'en' => (string)($en[$key] ?? ''),
        'ru' => (string)($ru[$key] ?? ''),
    ];
};

$catalogIcon = static function (string $id, array $meta, string $root, callable $loadLang): ?array {
    $raw = $meta['icon'] ?? null;
    if (!is_array($raw)) {
        return null;
    }
    $kind = strtolower(trim((string)($raw['kind'] ?? '')));
    $file = str_replace('\\', '/', trim((string)($raw['file'] ?? '')));
    if (!in_array($kind, ['brand', 'glyph'], true) || $file === '' || strpos($file, 'assets/catalog/') !== 0) {
        return null;
    }
    $mark = str_replace('\\', '/', trim((string)($raw['mark'] ?? '')));
    $brands = [];
    foreach (is_array($raw['brands'] ?? null) ? $raw['brands'] : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $bid = strtolower(trim((string)($row['id'] ?? '')));
        $bfile = str_replace('\\', '/', trim((string)($row['file'] ?? '')));
        if ($bid === '' || $bfile === '') {
            continue;
        }
        $nameKey = trim((string)($row['name'] ?? ''));
        $name = ['en' => '', 'ru' => '', 'zh' => ''];
        if ($nameKey !== '') {
            foreach (['en', 'ru', 'zh'] as $loc) {
                $name[$loc] = (string)($loadLang($id, $loc)[$nameKey] ?? '');
            }
        }
        $brands[] = [
            'id' => $bid,
            'file' => $bfile,
            'mark' => str_replace('\\', '/', trim((string)($row['mark'] ?? ''))),
            'wordmark' => !empty($row['wordmark']),
            'name' => $name,
            'source' => trim((string)($row['source'] ?? '')),
        ];
    }
    unset($root);

    return [
        'kind' => $kind,
        'wordmark' => !empty($raw['wordmark']),
        'file' => $file,
        'mark' => $mark,
        'source' => trim((string)($raw['source'] ?? '')),
        'brands' => $brands,
    ];
};

$modules = [];
$shards = [];
foreach (glob($root . '/modules/*/module.json') ?: [] as $manifestPath) {
    $raw = file_get_contents($manifestPath);
    $meta = json_decode((string)$raw, true);
    if (!is_array($meta) || empty($meta['id'])) {
        continue;
    }
    $id = (string)$meta['id'];
    if ($id === 'core' || isset($private[$id])) {
        continue;
    }
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
        continue;
    }
    $type = (string)($meta['type'] ?? 'product');
    if ($type === 'platform') {
        continue;
    }

    $catalog = is_array($meta['catalog'] ?? null) ? $meta['catalog'] : [];
    $categories = [];
    if (isset($catalog['categories']) && is_array($catalog['categories'])) {
        foreach ($catalog['categories'] as $c) {
            if (is_string($c) && $c !== '') {
                $categories[] = $c;
            }
        }
    }
    $legacy = trim((string)($catalog['category'] ?? ''));
    if ($legacy !== '' && !in_array($legacy, $categories, true)) {
        $categories[] = $legacy;
    }
    $tags = [];
    if (isset($catalog['tags']) && is_array($catalog['tags'])) {
        foreach ($catalog['tags'] as $tg) {
            if (is_string($tg) && $tg !== '') {
                $tags[] = $tg;
            }
        }
    }
    $maturity = strtolower(trim((string)($catalog['maturity'] ?? 'beta')));
    if (!in_array($maturity, ['alpha', 'beta', 'release'], true)) {
        $maturity = 'beta';
    }

    $nameKey = (string)($meta['name'] ?? '');
    $descKey = (string)($meta['description'] ?? '');
    $summaryKey = $id . '.module.summary';

    $index = [
        'id' => $id,
        'version' => (string)($meta['version'] ?? '0.0.0'),
        'type' => $type,
        'name' => $bilocale($id, $nameKey),
        'requires' => is_array($meta['requires'] ?? null) ? $meta['requires'] : [],
        'optionalRequires' => is_array($meta['optionalRequires'] ?? null) ? $meta['optionalRequires'] : [],
        'maturity' => $maturity,
        'categories' => array_values(array_unique($categories)),
        'tags' => array_values(array_unique($tags)),
        'icon' => $catalogIcon($id, $meta, $root, $loadLang),
    ];
    $detail = [
        'id' => $id,
        'description' => $bilocale($id, $descKey),
        'summary' => $bilocale($id, $summaryKey),
    ];

    $docsRel = trim((string)(($meta['agent'] ?? [])['docs'] ?? ''));
    if ($docsRel !== '' && is_file($root . '/' . $docsRel)) {
        $detail['agent'] = ['docs' => $docsRel];
    }

    if (is_array($meta['configurator'] ?? null) && is_string($meta['configurator']['role'] ?? null)) {
        $cfgr = $meta['configurator'];
        foreach (['title', 'pitch'] as $field) {
            if (!is_string($cfgr[$field] ?? null) || $cfgr[$field] === '') {
                unset($cfgr[$field]);
                continue;
            }
            $texts = [];
            foreach (['en', 'ru', 'zh'] as $locale) {
                $texts[$locale] = (string)($loadLang($id, $locale)[$cfgr[$field]] ?? '');
            }
            $cfgr[$field] = $texts;
        }
        $detail['configurator'] = $cfgr;
    }

    $modules[] = $index;
    $letter = $id[0];
    $shards[$letter][] = $detail;
}

usort($modules, static function (array $a, array $b): int {
    return strcmp($a['id'], $b['id']);
});
ksort($shards);

$shardNames = [];
$catalogDir = $root . '/catalog';
if (!is_dir($catalogDir) && !@mkdir($catalogDir, 0755, true) && !is_dir($catalogDir)) {
    fwrite(STDERR, "Cannot create catalog/\n");
    exit(1);
}
foreach (glob($catalogDir . '/*.json') ?: [] as $old) {
    @unlink($old);
}
foreach ($shards as $letter => $rows) {
    usort($rows, static function (array $a, array $b): int {
        return strcmp($a['id'], $b['id']);
    });
    $rel = 'catalog/' . $letter . '.json';
    $shardNames[] = $rel;
    $shardJson = json_encode(['schema' => 2, 'modules' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($shardJson === false || @file_put_contents($root . '/' . $rel, $shardJson . "\n") === false) {
        fwrite(STDERR, "Cannot write {$rel}\n");
        exit(1);
    }
}

$payload = [
    'schema' => 2,
    'generated_at' => gmdate('c'),
    'shards' => $shardNames,
    'modules' => $modules,
];

$json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($json === false) {
    fwrite(STDERR, "Failed to encode catalog\n");
    exit(1);
}

$dir = dirname($outPath);
if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
    fwrite(STDERR, "Cannot create {$dir}\n");
    exit(1);
}
if (@file_put_contents($outPath, $json . "\n") === false) {
    fwrite(STDERR, "Cannot write {$outPath}\n");
    exit(1);
}

echo 'Wrote ' . $outPath . ' (' . count($modules) . " modules, " . count($shardNames) . " shards)\n";
exit(0);
