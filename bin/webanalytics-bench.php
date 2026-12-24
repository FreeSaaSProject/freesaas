#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * In-process ingest bench for webanalytics aggregates.
 * Usage: php bin/webanalytics-bench.php [--events=100000] [--paths=200]
 */
$root = dirname(__DIR__);
require_once $root . '/app/bootstrap.php';
foreach (glob($root . '/modules/webanalytics/lib/*.php') ?: [] as $f) {
    require_once $f;
}

$events = 100000;
$paths = 200;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--events=')) {
        $events = max(1, (int)substr($arg, 9));
    }
    if (str_starts_with($arg, '--paths=')) {
        $paths = max(1, (int)substr($arg, 8));
    }
}

if (!WebAnalyticsRepository::ready()) {
    fwrite(STDERR, "schema missing: enable webanalytics and run migrations\n");
    exit(1);
}

$hosts = SiteHostsRepository::list(['limit' => 1]);
$host = $hosts['items'][0] ?? null;
if ($host === null) {
    fwrite(STDERR, "no site host\n");
    exit(1);
}
$hostId = (int)$host['id'];
$bind = WebAnalyticsRepository::ensureBinding($hostId);
WebAnalyticsRepository::saveBinding($hostId, [
    'tracking_enabled' => 1,
    'uniques_enabled' => 0,
    'timezone' => '',
]);
$bind = WebAnalyticsRepository::findBySiteKey((string)$bind['site_key']);
if ($bind === null) {
    fwrite(STDERR, "binding missing\n");
    exit(1);
}

$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36';
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';

$before = [];
foreach (['base_webanalytics_daily', 'base_webanalytics_pages', 'base_webanalytics_tech'] as $t) {
    $before[$t] = (int)Database::pdo()->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
}
$sizeBefore = (int)Database::pdo()->query(
    "SELECT SUM(data_length+index_length) FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_name LIKE 'base_webanalytics_%'"
)->fetchColumn();

$t0 = microtime(true);
$mem0 = memory_get_usage(true);
$cpu0 = function_exists('getrusage') ? getrusage() : null;
$accepted = 0;
$batch = [];
$flush = static function () use (&$batch, &$accepted, $bind): void {
    if ($batch === []) {
        return;
    }
    $res = WebAnalyticsCollect::accept([
        'k' => (string)$bind['site_key'],
        'e' => $batch,
    ], (string)$bind['host']);
    $accepted += (int)($res['accepted'] ?? 0);
    $batch = [];
};
for ($i = 0; $i < $events; $i++) {
    $path = '/p/' . ($i % $paths);
    $batch[] = [
        't' => 'page',
        'p' => $path,
        'r' => ($i % 7 === 0) ? 'https://www.google.com/' : '',
        'us' => ($i % 11 === 0) ? 'news' : '',
        'um' => ($i % 11 === 0) ? 'email' : '',
        'uc' => ($i % 11 === 0) ? 'spring' : '',
    ];
    if (count($batch) >= 20) {
        $flush();
    }
}
$flush();
$elapsed = microtime(true) - $t0;
$mem1 = memory_get_usage(true);
$cpu1 = function_exists('getrusage') ? getrusage() : null;
$cpuSec = null;
if (is_array($cpu0) && is_array($cpu1)) {
    $cpuSec = round(
        (($cpu1['ru_utime.tv_sec'] + $cpu1['ru_utime.tv_usec'] / 1e6)
            - ($cpu0['ru_utime.tv_sec'] + $cpu0['ru_utime.tv_usec'] / 1e6))
        + (($cpu1['ru_stime.tv_sec'] + $cpu1['ru_stime.tv_usec'] / 1e6)
            - ($cpu0['ru_stime.tv_sec'] + $cpu0['ru_stime.tv_usec'] / 1e6)),
        3
    );
}
$sizeAfter = (int)Database::pdo()->query(
    "SELECT SUM(data_length+index_length) FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_name LIKE 'base_webanalytics_%'"
)->fetchColumn();

$out = [
    'ok' => true,
    'events' => $events,
    'accepted' => $accepted,
    'seconds' => round($elapsed, 3),
    'eps' => $elapsed > 0 ? round($events / $elapsed, 1) : 0,
    'mem_delta_kb' => (int)(($mem1 - $mem0) / 1024),
    'mem_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
    'cpu_seconds' => $cpuSec,
    'db_bytes_before' => $sizeBefore,
    'db_bytes_after' => $sizeAfter,
    'db_bytes_delta' => $sizeAfter - $sizeBefore,
];
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
