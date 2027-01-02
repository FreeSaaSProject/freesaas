#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Data classification coverage: every enabled module that owns tables with columns whose names look like
 * personal data (tel, mail, passport, birth, address, token, ...) should classify them in module.json →
 * `data.tables` (or mark reviewed-harmless ones in `data.ignore`).
 *
 *   php bin/check-data-classes.php            report; exit 1 only on manifest errors
 *   php bin/check-data-classes.php --strict   exit 1 when anything is unclassified
 *   php bin/check-data-classes.php --json     machine-readable report
 *
 * Needs the database (columns come from information_schema); skips tables that do not exist.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
if (!is_dir(dirname(__DIR__) . '/modules/security')) {
    echo "SKIP modules/security is not on disk\n";
    exit(0);
}
foreach (['DataClass', 'DataPatterns', 'DataMap'] as $lib) {
    require_once dirname(__DIR__) . '/modules/security/lib/' . $lib . '.php';
}

$strict = in_array('--strict', $argv, true);
$json = in_array('--json', $argv, true);

$errors = [];
foreach (ModuleManager::all() as $id => $meta) {
    foreach (DataMap::validateManifest($meta) as $e) {
        $errors[] = "{$id}: {$e}";
    }
}
$undeclared = DataMap::undeclared();

if ($json) {
    echo json_encode(['errors' => $errors, 'undeclared' => $undeclared], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
} else {
    foreach ($errors as $e) {
        echo "FAIL  {$e}\n";
    }
    $by = [];
    foreach ($undeclared as $u) {
        $by[$u['module']][] = $u['table'] . '.' . $u['column'];
    }
    foreach ($by as $m => $cols) {
        echo ($strict ? 'FAIL' : 'NOTE') . "  {$m}: unclassified " . implode(', ', $cols) . "\n";
    }
    echo ($errors === [] && (!$strict || $undeclared === []) ? 'OK' : 'FAIL')
        . '  data classes: ' . count($undeclared) . ' unclassified column(s) in ' . count($by) . " module(s)\n";
}

exit($errors !== [] || ($strict && $undeclared !== []) ? 1 : 0);
