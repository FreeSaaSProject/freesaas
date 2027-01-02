#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Public route allow-list lock (CI / pre-PR).
 *
 * Runtime Health::platform.route_auth only catches public+permission/capability and /db.
 * This check fails when a new public route appears without an allow-list entry, or when
 * named locks (/db not public; bot webhooks POST-only) are broken.
 *
 * Allow-list data: `bin/public-routes.php` plus `modules/<id>/public-routes.php` for folders on disk.
 * Enable all modules in cfg/config.ini before running (CI does this).
 *
 * Public routes from private/gitignored packs (default: fp_berd, likespa; extra via PRIVATE_MODULES)
 * are skipped — they are not part of the public monorepo surface.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$privateModules = ['fp_berd' => true, 'likespa' => true];
$privateEnv = getenv('PRIVATE_MODULES');
if (is_string($privateEnv)) {
    foreach (explode(',', $privateEnv) as $p) {
        $p = trim($p);
        if ($p !== '' && preg_match('/^[a-z][a-z0-9_]*$/', $p)) {
            $privateModules[$p] = true;
        }
    }
}

/** @var array<string, array{methods: list<string>, why: string}> $platformAllowed */
$platformAllowed = require __DIR__ . '/public-routes.php';
if (!is_array($platformAllowed)) {
    fwrite(STDERR, "bin/public-routes.php must return the allow-list array\n");
    exit(1);
}

$moduleIds = [];
foreach (glob(dirname(__DIR__) . '/modules/*/module.json') ?: [] as $manifest) {
    $id = basename(dirname($manifest));
    if ($id !== '' && $id !== 'core') {
        $moduleIds[$id] = true;
        $moduleIds[str_replace('_', '-', $id)] = true;
    }
}
foreach ($platformAllowed as $path => $_meta) {
    if (!is_string($path) || strpos($path, '/agent/') !== 0) {
        continue;
    }
    $first = explode('/', substr($path, strlen('/agent/')), 2)[0];
    if ($first !== '' && isset($moduleIds[$first])) {
        fwrite(STDERR, "bin/public-routes.php must not list product /agent path {$path} (owner modules/" . str_replace('-', '_', $first) . ")\n");
        exit(1);
    }
}

$allowed = $platformAllowed;
foreach (glob(dirname(__DIR__) . '/modules/*/public-routes.php') ?: [] as $modFile) {
    $modId = basename(dirname($modFile));
    if (isset($privateModules[$modId])) {
        continue;
    }
    $extra = require $modFile;
    if (!is_array($extra)) {
        fwrite(STDERR, $modFile . " must return the allow-list array\n");
        exit(1);
    }
    foreach ($extra as $path => $meta) {
        $allowed[(string)$path] = $meta;
    }
}

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

$routes = ModuleManager::routes();

// Named lock: /db must never be public
$dbRoute = $routes['/db'] ?? null;
$assert(!(is_array($dbRoute) && !empty($dbRoute['public'])), '/db is not public');

// Named lock: bot webhooks POST-only when public
foreach (['/bots/webhook/telegram/{channel}', '/bots/webhook/max/{channel}', '/assistant-groups/webhook/max'] as $wh) {
    $r = $routes[$wh] ?? null;
    if (!is_array($r) || empty($r['public'])) {
        continue;
    }
    $methods = array_map('strtoupper', $r['methods'] ?? ['GET']);
    $assert($methods === ['POST'], $wh . ' public methods must be POST-only (got ' . implode(',', $methods) . ')');
}

$public = [];
$skippedPrivate = 0;
foreach ($routes as $path => $route) {
    if (!is_array($route) || empty($route['public'])) {
        continue;
    }
    $mod = (string)($route['module'] ?? '');
    if ($mod !== '' && isset($privateModules[$mod])) {
        $skippedPrivate++;
        continue;
    }
    $methods = array_map('strtoupper', $route['methods'] ?? ['GET']);
    sort($methods);
    $public[$path] = $methods;
}

ksort($public);
$violations = [];

foreach ($public as $path => $methods) {
    if (!isset($allowed[$path])) {
        $violations[] = $path . ' public but not in allow-list (methods=' . implode(',', $methods) . ')';
        continue;
    }
    $want = array_map('strtoupper', $allowed[$path]['methods']);
    sort($want);
    foreach ($methods as $m) {
        if (!in_array($m, $want, true)) {
            $violations[] = $path . ' public method ' . $m . ' not allowed (allow=' . implode(',', $want) . ')';
        }
    }
}

foreach ($violations as $v) {
    $assert(false, $v);
}

$stale = [];
foreach ($allowed as $path => $meta) {
    if (!isset($public[$path])) {
        $stale[] = $path;
    }
}

echo 'public routes: ' . count($public) . "\n";
echo 'allow-list: ' . count($allowed) . "\n";
echo 'violations: ' . count($violations) . "\n";
if ($skippedPrivate > 0) {
    echo 'skipped private-module public routes: ' . $skippedPrivate . "\n";
}
if ($stale !== []) {
    echo 'allow-list entries not currently public (module off or removed): ' . count($stale) . "\n";
    foreach (array_slice($stale, 0, 20) as $p) {
        echo '  stale: ' . $p . "\n";
    }
}

if ($failed > 0) {
    echo "FAILED ($failed)\n";
    exit(1);
}
echo "OK\n";
exit(0);
