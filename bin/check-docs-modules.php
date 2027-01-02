#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Docs drift guard (filesystem only, no DB):
 *   - every modules/<id> on disk has <id>.module.summary;
 *   - docs/MODULES.md lists every on-disk module (generated);
 *   - docs/TABLE_MAP.md stays readable;
 *   - docs/agents/*.md is either a platform contract or absent.
 *
 * Instance packs (private denylist) are skipped. `--strict` also fails when
 * docs/MODULES.md lists a module whose folder is missing (full monorepo CI).
 * Without `--strict`, missing folders are allowed so a sparse instance stays green.
 *
 * Usage: php bin/check-docs-modules.php [--strict] [--format=json]
 * Exit: 0 ok, 1 fail
 */
$root = dirname(__DIR__);
$json = in_array('--format=json', $argv, true) || in_array('--json', $argv, true);
$strict = in_array('--strict', $argv, true);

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

$platformDocs = array_fill_keys([
    'README.md', 'QUICKSTART.md', 'install.md', 'cron.md', 'long-jobs.md', 'migrations.md',
    'create-module.md', 'modify-module.md', 'authoring-contract.md', 'remote-api.md', 'agent-surfaces.md',
    'security-review-guide.md', 'security-hardening-checklist.md', 'workers.md', 'update.md', 'repair.md', 'upstream.md',
    'localization.md', 'debugging.md', 'module-agent-api.md',
    'DISTRIBUTION_REPORT.md', 'skill-activation-matrix.md', 'themes.md', 'db-backup.md',
], true);

$errors = [];
$tableMap = (string)@file_get_contents($root . '/docs/TABLE_MAP.md');
if ($tableMap === '') {
    $errors[] = 'docs/TABLE_MAP.md not readable';
}

foreach (glob($root . '/docs/agents/*.md') ?: [] as $file) {
    $name = basename($file);
    if (!isset($platformDocs[$name])) {
        $errors[] = "docs/agents/{$name}: product runbooks belong in the owning module folder";
    }
}

$modulesDoc = (string)@file_get_contents($root . '/docs/MODULES.md');
$documented = [];
if ($modulesDoc !== '' && preg_match_all('/^\|\s*`([a-z0-9_]+)`\s*\|/m', $modulesDoc, $mm)) {
    $documented = array_fill_keys($mm[1], true);
} elseif ($modulesDoc === '') {
    $errors[] = 'docs/MODULES.md not readable';
}

$modules = [];
$onDisk = [];
$missingModules = [];
$skipped = [];
$missingSummary = [];
foreach (glob($root . '/modules/*/module.json') ?: [] as $file) {
    $data = json_decode((string)file_get_contents($file), true);
    if (!is_array($data) || empty($data['id'])) {
        continue;
    }
    $id = (string)$data['id'];
    $onDisk[$id] = true;
    if (isset($private[$id])) {
        $skipped[] = $id;
        continue;
    }
    $modules[$id] = true;
    $summary = '';
    foreach (['en', 'ru', 'zh'] as $locale) {
        $lang = $root . '/modules/' . $id . '/lang/' . $locale . '.php';
        if (!is_file($lang)) {
            continue;
        }
        $map = require $lang;
        if (is_array($map) && trim((string)($map[$id . '.module.summary'] ?? '')) !== '') {
            $summary = '1';
            break;
        }
    }
    if ($summary === '') {
        $missingSummary[] = $id;
    }
    if ($documented !== [] && !isset($documented[$id])) {
        $missingModules[] = $id;
    }
}

$stale = [];
if ($strict) {
    foreach (array_keys($documented) as $id) {
        if (isset($modules[$id]) || isset($onDisk[$id]) || isset($private[$id])) {
            continue;
        }
        $stale[] = $id;
    }
}

foreach ($missingSummary as $id) {
    $errors[] = "modules/{$id}: missing {$id}.module.summary";
}
foreach ($missingModules as $id) {
    $errors[] = "docs/MODULES.md: no row for module `{$id}` — run php bin/build-modules-doc.php";
}
foreach ($stale as $id) {
    $errors[] = "docs/MODULES.md: row `{$id}` has no modules/{$id}/module.json";
}

$ok = $errors === [];
if ($json) {
    echo json_encode([
        'ok' => $ok,
        'modules' => count($modules),
        'skipped' => $skipped,
        'missing_modules' => $missingModules,
        'missing_summary' => $missingSummary,
        'stale_rows' => $stale,
        'errors' => $errors,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit($ok ? 0 : 1);
}
if (!$ok) {
    foreach ($errors as $e) {
        fwrite(STDERR, "FAIL {$e}\n");
    }
    fwrite(STDERR, 'docs-modules check failed (' . count($errors) . ")\n");
    exit(1);
}
if ($skipped !== []) {
    echo 'NOTE skipped (private pack): ' . implode(', ', $skipped) . "\n";
}
echo 'docs-modules check ok (' . count($modules) . " modules)\n";
exit(0);
