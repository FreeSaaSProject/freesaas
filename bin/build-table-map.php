#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Generate docs/TABLE_MAP.md from module.json tables[] and uses_tables.
 * Hand exceptions: docs/table-map-exceptions.md.
 *
 * Usage: php bin/build-table-map.php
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
    $tables = [];
    foreach (is_array($meta['tables'] ?? null) ? $meta['tables'] : [] as $t) {
        if (is_string($t) && $t !== '') {
            $tables[] = '`' . $t . '`';
        }
    }
    if ($tables !== []) {
        $rows[] = '| ' . implode(', ', $tables) . ' | ' . $id . ' | Owned tables (`tables[]`) |';
    }
    foreach (is_array($meta['uses_tables'] ?? null) ? $meta['uses_tables'] : [] as $use) {
        if (is_string($use) && $use !== '') {
            $rows[] = '| `' . $use . '` | ' . $id . ' (usage) | Foreign table usage |';
            continue;
        }
        if (!is_array($use)) {
            continue;
        }
        $tablesCell = trim((string)($use['tables'] ?? $use['table'] ?? ''));
        $owner = trim((string)($use['owner'] ?? ($id . ' (usage)')));
        $note = trim((string)($use['note'] ?? ''));
        if ($tablesCell === '') {
            continue;
        }
        $rows[] = '| ' . $tablesCell . ' | ' . $owner . ' | ' . $note . ' |';
    }
}

$md = "# FreeSaaS table ownership map\n\n";
$md .= "Generated from `modules/*/module.json` → `tables` and `uses_tables`. Do not edit by hand — run `php bin/build-table-map.php`.\n\n";
$md .= "Runtime code uses **`base_*` tables only**. Each product module owns the tables in `tables[]` (exclusive ownership for uninstall dump/DROP). Foreign `ALTER`/usage belongs in `uses_tables`. Exceptions the manifest cannot express: [`table-map-exceptions.md`](table-map-exceptions.md).\n\n";
$md .= "Module inventory: [`MODULES.md`](MODULES.md).\n\n";
$md .= "| Table(s) | Owner module | Notes |\n|---|---|---|\n";
$md .= implode("\n", $rows) . "\n";

$ex = (string)@file_get_contents($root . '/docs/table-map-exceptions.md');
if ($ex !== '' && preg_match_all('/^\|.+\|$/m', $ex, $mm)) {
    $md .= "\n## Exceptions\n\n| Table(s) | Owner module | Notes |\n|---|---|---|\n";
    foreach ($mm[0] as $line) {
        if (strpos($line, 'Table(s)') !== false || preg_match('/^\|\s*-+/', $line)) {
            continue;
        }
        $md .= $line . "\n";
    }
}

$md .= "\nWhen adding tables: declare them in the owning module’s `module.json` `tables` and create via additive migrations. Foreign `ALTER`/usage goes in `uses_tables`.\n";

if (file_put_contents($root . '/docs/TABLE_MAP.md', $md) === false) {
    fwrite(STDERR, "Cannot write docs/TABLE_MAP.md\n");
    exit(1);
}
echo 'Wrote docs/TABLE_MAP.md (' . count($rows) . " generated rows)\n";
