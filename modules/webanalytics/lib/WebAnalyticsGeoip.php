<?php
declare(strict_types=1);

final class WebAnalyticsGeoip
{
    private static ?WebAnalyticsMmdb $db = null;
    private static bool $tried = false;

    public static function country(string $ip): string
    {
        $db = self::db();
        if ($db === null) {
            return 'ZZ';
        }
        try {
            return $db->countryIso($ip);
        } catch (Throwable $e) {
            return 'ZZ';
        }
    }

    public static function available(): bool
    {
        return is_file(WebAnalyticsConfig::geoipPath());
    }

    public static function installFromUpload(string $tmpPath): void
    {
        if (!is_file($tmpPath) || filesize($tmpPath) < 64) {
            throw new InvalidArgumentException(t('webanalytics.geoip.err.invalid'));
        }
        if (filesize($tmpPath) > 80 * 1024 * 1024) {
            throw new InvalidArgumentException(t('webanalytics.geoip.err.too_large'));
        }
        try {
            $probe = new WebAnalyticsMmdb($tmpPath);
            $probe->countryIso('1.1.1.1');
        } catch (Throwable $e) {
            throw new InvalidArgumentException(t('webanalytics.geoip.err.invalid'));
        }
        $dir = WebAnalyticsConfig::geoipDir();
        $root = dirname($dir);
        if (!is_dir($root) && !mkdir($root, 0770, true) && !is_dir($root)) {
            throw new RuntimeException(t('webanalytics.geoip.err.write'));
        }
        $deny = $root . '/.htaccess';
        if (!is_file($deny)) {
            @file_put_contents($deny, "Require all denied\nDeny from all\n");
        }
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException(t('webanalytics.geoip.err.write'));
        }
        $dest = WebAnalyticsConfig::geoipPath();
        $tmpDest = $dest . '.tmp';
        if (!copy($tmpPath, $tmpDest)) {
            throw new RuntimeException(t('webanalytics.geoip.err.write'));
        }
        if (!rename($tmpDest, $dest)) {
            @unlink($tmpDest);
            throw new RuntimeException(t('webanalytics.geoip.err.write'));
        }
        self::$db = null;
        self::$tried = false;
    }

    public static function installFromPath(string $path): void
    {
        self::installFromUpload($path);
    }

    private static function db(): ?WebAnalyticsMmdb
    {
        if (self::$tried) {
            return self::$db;
        }
        self::$tried = true;
        $path = WebAnalyticsConfig::geoipPath();
        if (!is_file($path)) {
            return null;
        }
        try {
            self::$db = new WebAnalyticsMmdb($path);
        } catch (Throwable $e) {
            self::$db = null;
        }
        return self::$db;
    }
}
