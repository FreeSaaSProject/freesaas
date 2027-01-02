#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Generate docs/MODULES.md from modules/<id>/module.json + <id>.module.summary.
 *
 * Usage: php bin/build-modules-doc.php
 */

$root = dirname(__DIR__);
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

$loadSummary = static function (string $id) use ($root): string {
    foreach (['en', 'ru'] as $locale) {
        $path = $root . '/modules/' . $id . '/lang/' . $locale . '.php';
        if (!is_file($path)) {
            continue;
        }
        $map = require $path;
        if (is_array($map)) {
            $s = trim((string)($map[$id . '.module.summary'] ?? ''));
            if ($s !== '') {
                return $s;
            }
        }
    }
    return '';
};

$rows = [];
foreach (glob($root . '/modules/*/module.json') ?: [] as $file) {
    $meta = json_decode((string)file_get_contents($file), true);
    if (!is_array($meta) || empty($meta['id'])) {
        continue;
    }
    $id = (string)$meta['id'];
    if (isset($private[$id])) {
        continue;
    }
    $role = $loadSummary($id);
    if ($role === '') {
        $role = $id;
    }
    $docs = trim((string)(($meta['agent']['docs'] ?? '')));
    if ($docs !== '') {
        $role .= ' — [`' . $docs . '`](../' . $docs . ')';
    }
    $rows[$id] = $role;
}
ksort($rows);

$md = "# FreeSaaS module inventory\n\n";
$md .= "Generated from `modules/*/module.json` and `<id>.module.summary`. Do not edit by hand — run `php bin/build-modules-doc.php`.\n\n";
$md .= "Runtime discovery is `modules/<id>/module.json`. Table ownership: [`TABLE_MAP.md`](TABLE_MAP.md). Hard rules: [`../AGENTS.md`](../AGENTS.md).\n\n";
$md .= "| id | Role |\n|----|------|\n";
foreach ($rows as $id => $role) {
    $role = str_replace(["\n", '|'], [' ', '\\|'], $role);
    $md .= '| `' . $id . '` | ' . $role . " |\n";
}

$out = $root . '/docs/MODULES.md';
if (file_put_contents($out, $md) === false) {
    fwrite(STDERR, "Cannot write docs/MODULES.md\n");
    exit(1);
}
echo 'Wrote docs/MODULES.md (' . count($rows) . " modules)\n";
