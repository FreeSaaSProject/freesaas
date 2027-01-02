#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Agent coverage lock (CI / pre-PR): UI routes and POST actions must stay reachable via agent.ops.
 *
 * Static scan of every modules/<id>/ on disk (no DB):
 * - route coverage: each module.json routes.pages path has at least one agent.ops entry with that path;
 * - action coverage: each POST action literal in pages/*.php (`$action === 'x'`, `$_POST['action'] … === 'x'`)
 *   appears in an op of the same module (parameters.properties.action.enum or "action=x" in description);
 * - op retention: op ids listed in the baseline must still exist.
 *
 * Gaps already present are frozen in modules/<id>/agent-coverage-baseline.json. A new gap or a removed op fails.
 *
 * Instance packs — modules that are neither in the baseline nor in modules-catalog.json (own repo) —
 * are skipped, so `bin/smoke.php` stays green on an instance. `--strict` (CI) still checks unknown
 * on-disk modules, except the private denylist (default `fp_berd`, `likespa`, extra via PRIVATE_MODULES).
 *
 * Usage: php bin/check-agent-coverage.php [--update-baseline] [--module=<id>] [--strict] [--format=json]
 * Exit: 0 ok, 1 fail
 */
$root = dirname(__DIR__);
$update = in_array('--update-baseline', $argv, true);
$json = in_array('--format=json', $argv, true);
$strict = in_array('--strict', $argv, true);
$onlyModule = null;
foreach ($argv as $arg) {
    if (strpos($arg, '--module=') === 0) {
        $onlyModule = substr($arg, strlen('--module='));
    }
}
if ($onlyModule !== null && !preg_match('/^[a-z][a-z0-9_]*$/', $onlyModule)) {
    fwrite(STDERR, "invalid --module id\n");
    exit(1);
}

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

require_once $root . '/app/AgentCoverage.php';

$current = AgentCoverage::scanAll($root, $onlyModule !== null ? [$onlyModule] : null);

if ($update) {
    // Private modules never enter the public baseline, even when present on disk.
    foreach (array_keys($current) as $id) {
        if (isset($private[$id])) {
            unset($current[$id]);
        }
    }
    if ($onlyModule !== null) {
        if (!isset($current[$onlyModule])) {
            fwrite(STDERR, "module not found or private: {$onlyModule}\n");
            exit(1);
        }
        AgentCoverage::writeBaseline($root, $current, $onlyModule);
        echo "baseline updated: " . AgentCoverage::baselineFile($root, $onlyModule) . "\n";
        exit(0);
    }
    AgentCoverage::writeBaseline($root, $current);
    echo "baseline updated: " . AgentCoverage::baselineDir($root) . " (" . count($current) . " modules)\n";
    exit(0);
}

$baseModules = AgentCoverage::baseline($root);
$baselineLabel = is_dir(AgentCoverage::baselineDir($root))
    ? 'modules/<id>/agent-coverage-baseline.json'
    : 'docs/agents/agent-coverage-baseline.json';

// Shipped = module folders on disk, minus the private denylist.
$shipped = [];
foreach (glob($root . '/modules/*/module.json') ?: [] as $mf) {
    $sid = basename(dirname($mf));
    if ($sid !== '' && !isset($private[$sid])) {
        $shipped[$sid] = true;
    }
}

$errors = [];
foreach (array_keys($baseModules) as $bid) {
    if (!isset($private[$bid])) {
        continue;
    }
    // Gitignored instance packs may keep a local baseline; CI checkouts do not have the folder.
    $tracked = false;
    $baselinePath = AgentCoverage::baselineFile($root, $bid);
    if (is_file($baselinePath)) {
        $git = [];
        exec('git -C ' . escapeshellarg($root) . ' ls-files --error-unmatch -- ' . escapeshellarg('modules/' . $bid . '/agent-coverage-baseline.json') . ' 2>/dev/null', $git, $code);
        $tracked = $code === 0;
    }
    if ($tracked) {
        $errors[] = "$bid: private module listed in the public baseline — strip it from {$baselineLabel}";
    }
    unset($baseModules[$bid]);
}
$improved = [];
$skipped = [];
foreach ($current as $id => $cur) {
    if (isset($private[$id])
        || (!$strict && $shipped !== null && !isset($baseModules[$id]) && !isset($shipped[$id]))
    ) {
        $skipped[] = (string)$id;
        unset($current[$id]);
        continue;
    }
    $base = $baseModules[$id] ?? ['ops' => [], 'uncovered_routes' => [], 'uncovered_actions' => []];
    foreach (array_diff($base['ops'] ?? [], $cur['ops']) as $lost) {
        $errors[] = "$id: agent op removed: $lost";
    }
    foreach (array_diff($cur['uncovered_routes'], $base['uncovered_routes'] ?? []) as $r) {
        $errors[] = "$id: route without agent op: $r";
    }
    foreach (array_diff($cur['uncovered_actions'], $base['uncovered_actions'] ?? []) as $a) {
        $errors[] = "$id: POST action without agent op: $a";
    }
    $fixed = array_merge(
        array_diff($base['uncovered_routes'] ?? [], $cur['uncovered_routes']),
        array_diff($base['uncovered_actions'] ?? [], $cur['uncovered_actions'])
    );
    if ($fixed !== [] || array_diff($cur['ops'], $base['ops'] ?? []) !== []) {
        $improved[] = $id;
    }
}

$ok = $errors === [];
if ($json) {
    echo json_encode(['ok' => $ok, 'errors' => $errors, 'improved' => $improved, 'skipped' => $skipped], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    foreach ($errors as $e) {
        echo "FAIL  $e\n";
    }
    if ($skipped !== []) {
        echo "NOTE  skipped (not in baseline or modules-catalog.json, instance pack): " . implode(', ', $skipped) . "\n";
    }
    if ($improved !== []) {
        echo "NOTE  coverage grew in: " . implode(', ', $improved) . " — run with --update-baseline and commit the baseline\n";
    }
    $routes = array_sum(array_map(static fn(array $m): int => count($m['uncovered_routes']), $current));
    $acts = array_sum(array_map(static fn(array $m): int => count($m['uncovered_actions']), $current));
    $opsN = array_sum(array_map(static fn(array $m): int => count($m['ops']), $current));
    echo ($ok ? 'OK' : 'FAIL') . "  agent coverage: ops=$opsN, frozen gaps routes=$routes actions=$acts\n";
}
exit($ok ? 0 : 1);
