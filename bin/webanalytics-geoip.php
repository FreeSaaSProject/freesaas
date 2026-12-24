#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Install a local country MMDB into var/webanalytics/geoip/country.mmdb.
 * Usage: php bin/webanalytics-geoip.php /path/to/country.mmdb
 */
$root = dirname(__DIR__);
require_once $root . '/app/bootstrap.php';
require_once $root . '/modules/webanalytics/lib/WebAnalyticsConfig.php';
require_once $root . '/modules/webanalytics/lib/WebAnalyticsMmdb.php';
require_once $root . '/modules/webanalytics/lib/WebAnalyticsGeoip.php';

$path = $argv[1] ?? '';
if ($path === '' || !is_file($path)) {
    fwrite(STDERR, "Usage: php bin/webanalytics-geoip.php /path/to/country.mmdb\n");
    exit(1);
}
WebAnalyticsGeoip::installFromPath($path);
echo json_encode(['ok' => true, 'geoip' => WebAnalyticsConfig::geoipMeta()], JSON_UNESCAPED_SLASHES) . "\n";
