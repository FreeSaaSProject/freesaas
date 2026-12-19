<?php
declare(strict_types=1);

/**
 * First-boot and env overlay for the official image.
 * Does not rotate salts that are already set.
 */

$root = '/var/www/html';
$cfgDir = $root . '/cfg';
$cfg = $cfgDir . '/config.ini';
$exampleCandidates = [
    $cfgDir . '/config.example.ini',
    '/usr/local/share/freesaas/config.example.ini',
];

foreach ([$cfgDir, $cfgDir . '/modules', $root . '/var', $root . '/log', $root . '/assets/uploads/logo'] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fwrite(STDERR, "Cannot create $dir\n");
        exit(1);
    }
}

if (!is_file($cfg)) {
    $example = null;
    foreach ($exampleCandidates as $candidate) {
        if (is_file($candidate)) {
            $example = $candidate;
            break;
        }
    }
    if ($example === null) {
        fwrite(STDERR, "Missing config.example.ini\n");
        exit(1);
    }
    if (!copy($example, $cfg)) {
        fwrite(STDERR, "Cannot write $cfg\n");
        exit(1);
    }
}

$lines = file($cfg, FILE_IGNORE_NEW_LINES);
if ($lines === false) {
    fwrite(STDERR, "Cannot read $cfg\n");
    exit(1);
}

$quote = static function (string $value): string {
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
};

$set = static function (array $lines, string $section, string $key, string $value) use ($quote): array {
    $in = false;
    $done = false;
    foreach ($lines as $i => $line) {
        if (preg_match('/^\s*\[([^\]]+)\]\s*$/', $line, $m)) {
            $in = strcasecmp($m[1], $section) === 0;
            continue;
        }
        if ($in && preg_match('/^\s*' . preg_quote($key, '/') . '\s*=/', $line)) {
            $lines[$i] = $key . '=' . $quote($value);
            $done = true;
            break;
        }
    }
    if (!$done) {
        fwrite(STDERR, "Cannot set [$section] $key\n");
        exit(1);
    }
    return $lines;
};

$read = static function (array $lines, string $section, string $key): string {
    $in = false;
    foreach ($lines as $line) {
        if (preg_match('/^\s*\[([^\]]+)\]\s*$/', $line, $m)) {
            $in = strcasecmp($m[1], $section) === 0;
            continue;
        }
        if ($in && preg_match('/^\s*' . preg_quote($key, '/') . '\s*=\s*"?([^"]*)"?\s*$/', $line, $m)) {
            return $m[1];
        }
    }
    return '';
};

$map = [
    'FREESAAS_DB_HOST' => ['connect', 'host'],
    'FREESAAS_DB_USER' => ['connect', 'user_db'],
    'FREESAAS_DB_PASS' => ['connect', 'pass_db'],
    'FREESAAS_DB_NAME' => ['connect', 'dbase'],
];
foreach ($map as $env => [$section, $key]) {
    $value = getenv($env);
    if ($value !== false && $value !== '') {
        $lines = $set($lines, $section, $key, $value);
    }
}

foreach (['cookie' => 'CHANGE_ME_COOKIE_SALT', 'site' => 'CHANGE_ME_SITE_SALT'] as $key => $placeholder) {
    $current = $read($lines, 'salts', $key);
    if ($current === '' || $current === $placeholder) {
        $lines = $set($lines, 'salts', $key, bin2hex(random_bytes(24)));
    }
}

if (file_put_contents($cfg, implode("\n", $lines) . "\n") === false) {
    fwrite(STDERR, "Cannot save $cfg\n");
    exit(1);
}
