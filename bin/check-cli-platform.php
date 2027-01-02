#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Platform CLI must not hardcode product module commands or paths.
 * Module commands register from enabled-module bootstrap via Cli::register.
 * Exit: 0 ok, 1 fail
 */
$root = dirname(__DIR__);
$cli = (string)file_get_contents($root . '/bin/freesaas.php');
$failed = 0;

$bannedCases = [
    'core', 'demo', 'bot', 'bots', 'assistant', 'backups', 'sites',
    'ai-employees', 'import', 'security', 'news',
];
foreach ($bannedCases as $name) {
    if (preg_match("/case\\s+'" . preg_quote($name, '/') . "'\\s*:/", $cli) === 1) {
        echo "FAIL bin/freesaas.php still dispatches product command: {$name}\n";
        $failed++;
    }
}

if (preg_match_all('#modules/([a-z][a-z0-9_]*)/#', $cli, $m) > 0) {
    foreach (array_unique($m[1]) as $id) {
        if ($id === 'core') {
            continue;
        }
        echo "FAIL bin/freesaas.php references modules/{$id}/\n";
        $failed++;
    }
}

require_once $root . '/app/bootstrap.php';

$owned = [
    'bots' => 'bots',
    'sites' => 'sites',
    'backups' => 'backups',
    'import' => 'import',
    'demo' => 'demo',
    'assistant' => 'assistant',
    'security' => 'security',
    'ai-employees' => 'ai_employees',
    'news' => 'news',
];
foreach ($owned as $cmd => $module) {
    $onDisk = is_dir($root . '/modules/' . $module);
    $enabled = $onDisk && ModuleManager::isEnabled($module);
    $has = Cli::has($cmd);
    if ($enabled && !$has) {
        echo "FAIL enabled module {$module} did not register CLI command {$cmd}\n";
        $failed++;
    }
    if (!$enabled && $has) {
        echo "FAIL CLI command {$cmd} registered while module {$module} is off\n";
        $failed++;
    }
}
if (Cli::has('bot') || Cli::has('core')) {
    echo "FAIL retired CLI names bot/core are still registered\n";
    $failed++;
}

if ($failed === 0) {
    echo "OK  platform CLI has no product command dispatch\n";
    exit(0);
}
exit(1);
