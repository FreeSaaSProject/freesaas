#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * First-party unit runner (no Composer / PHPUnit).
 * Each tests/*.php returns array<string, callable>.
 *
 * Usage: php bin/unit.php [--format=json]
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$json = in_array('--format=json', $argv, true) || in_array('--json', $argv, true);
$root = dirname(__DIR__);
$files = glob($root . '/tests/*.php') ?: [];
sort($files);

$passed = 0;
$failed = 0;
$cases = [];

foreach ($files as $file) {
    if (basename($file) === 'assert.php') {
        continue;
    }
    $suite = require $file;
    if (!is_array($suite)) {
        $failed++;
        $cases[] = ['file' => basename($file), 'name' => '(suite)', 'ok' => false, 'error' => 'must return array of tests'];
        continue;
    }
    foreach ($suite as $name => $fn) {
        if (!is_callable($fn)) {
            $failed++;
            $cases[] = ['file' => basename($file), 'name' => (string)$name, 'ok' => false, 'error' => 'not callable'];
            continue;
        }
        try {
            $fn();
            $passed++;
            $cases[] = ['file' => basename($file), 'name' => (string)$name, 'ok' => true];
        } catch (Throwable $e) {
            $failed++;
            $cases[] = [
                'file' => basename($file),
                'name' => (string)$name,
                'ok' => false,
                'error' => $e->getMessage(),
            ];
        }
    }
}

$out = [
    'ok' => $failed === 0,
    'passed' => $passed,
    'failed' => $failed,
    'cases' => $cases,
];

if ($json) {
    Cli::setJson(true);
    Cli::emit($out, $failed === 0 ? Cli::EXIT_OK : Cli::EXIT_FAIL);
}

foreach ($cases as $c) {
    if (!empty($c['ok'])) {
        echo 'OK  ' . $c['file'] . ' :: ' . $c['name'] . "\n";
        continue;
    }
    echo 'FAIL  ' . $c['file'] . ' :: ' . $c['name'] . ' — ' . ($c['error'] ?? '') . "\n";
}
echo ($failed === 0 ? 'OK' : 'FAILED') . "  passed={$passed} failed={$failed}\n";
exit($failed === 0 ? 0 : 1);
