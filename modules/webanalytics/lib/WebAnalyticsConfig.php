<?php
declare(strict_types=1);

final class WebAnalyticsConfig
{
    private const SECTION = 'webanalytics';

    public static function retentionDays(): int
    {
        return max(7, min(3650, (int)Config::get(self::SECTION, 'retention_days', 395)));
    }

    public static function maxPathsPerDay(): int
    {
        return max(20, min(5000, (int)Config::get(self::SECTION, 'max_paths_per_day', 500)));
    }

    public static function maxReferrersPerDay(): int
    {
        return max(10, min(2000, (int)Config::get(self::SECTION, 'max_referrers_per_day', 200)));
    }

    public static function maxUtmPerDay(): int
    {
        return max(10, min(2000, (int)Config::get(self::SECTION, 'max_utm_per_day', 200)));
    }

    public static function maxPathLen(): int
    {
        return max(32, min(255, (int)Config::get(self::SECTION, 'max_path_len', 255)));
    }

    public static function maxReferrerLen(): int
    {
        return max(16, min(255, (int)Config::get(self::SECTION, 'max_referrer_len', 255)));
    }

    public static function maxUtmLen(): int
    {
        return max(8, min(64, (int)Config::get(self::SECTION, 'max_utm_len', 64)));
    }

    public static function maxBodyBytes(): int
    {
        return max(1024, min(65536, (int)Config::get(self::SECTION, 'max_body_bytes', 16384)));
    }

    public static function maxBatch(): int
    {
        return max(1, min(50, (int)Config::get(self::SECTION, 'max_batch', 20)));
    }

    public static function ratePerMinute(): int
    {
        return max(10, min(2000, (int)Config::get(self::SECTION, 'rate_per_minute', 120)));
    }

    public static function publicUrl(): string
    {
        $url = rtrim(trim((string)Config::get(self::SECTION, 'public_url', '')), '/');
        if ($url !== '') {
            return $url;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    public static function collectUrl(): string
    {
        return self::publicUrl() . '/webanalytics/collect';
    }

    public static function trackerUrl(): string
    {
        return self::publicUrl() . '/webanalytics/t.js';
    }

    public static function geoipDir(): string
    {
        return base_path('var/webanalytics/geoip');
    }

    public static function geoipPath(): string
    {
        return self::geoipDir() . '/country.mmdb';
    }

    /** @param array<string,mixed> $in */
    public static function save(array $in): void
    {
        if (isset($in['retention_days'])) {
            Config::set(self::SECTION, 'retention_days', (string)max(7, min(3650, (int)$in['retention_days'])));
        }
        if (isset($in['max_paths_per_day'])) {
            Config::set(self::SECTION, 'max_paths_per_day', (string)max(20, min(5000, (int)$in['max_paths_per_day'])));
        }
        if (isset($in['max_referrers_per_day'])) {
            Config::set(self::SECTION, 'max_referrers_per_day', (string)max(10, min(2000, (int)$in['max_referrers_per_day'])));
        }
        if (isset($in['max_utm_per_day'])) {
            Config::set(self::SECTION, 'max_utm_per_day', (string)max(10, min(2000, (int)$in['max_utm_per_day'])));
        }
        if (isset($in['max_path_len'])) {
            Config::set(self::SECTION, 'max_path_len', (string)max(32, min(255, (int)$in['max_path_len'])));
        }
        if (isset($in['max_referrer_len'])) {
            Config::set(self::SECTION, 'max_referrer_len', (string)max(16, min(255, (int)$in['max_referrer_len'])));
        }
        if (isset($in['max_utm_len'])) {
            Config::set(self::SECTION, 'max_utm_len', (string)max(8, min(64, (int)$in['max_utm_len'])));
        }
        if (isset($in['rate_per_minute'])) {
            Config::set(self::SECTION, 'rate_per_minute', (string)max(10, min(2000, (int)$in['rate_per_minute'])));
        }
        if (array_key_exists('public_url', $in)) {
            Config::set(self::SECTION, 'public_url', rtrim(trim((string)$in['public_url']), '/'));
        }
    }

    /** @return array<string,mixed> */
    public static function summary(): array
    {
        $geo = self::geoipMeta();
        return [
            'retention_days' => self::retentionDays(),
            'max_paths_per_day' => self::maxPathsPerDay(),
            'max_referrers_per_day' => self::maxReferrersPerDay(),
            'max_utm_per_day' => self::maxUtmPerDay(),
            'max_path_len' => self::maxPathLen(),
            'max_referrer_len' => self::maxReferrerLen(),
            'max_utm_len' => self::maxUtmLen(),
            'rate_per_minute' => self::ratePerMinute(),
            'public_url' => (string)Config::get(self::SECTION, 'public_url', ''),
            'collect_url' => self::collectUrl(),
            'tracker_url' => self::trackerUrl(),
            'geoip' => $geo,
        ];
    }

    /** @return array{present:bool,bytes:int,mtime:int,name:string,type:string} */
    public static function geoipMeta(): array
    {
        $path = self::geoipPath();
        if (!is_file($path)) {
            return ['present' => false, 'bytes' => 0, 'mtime' => 0, 'name' => '', 'type' => ''];
        }
        return [
            'present' => true,
            'bytes' => (int)filesize($path),
            'mtime' => (int)filemtime($path),
            'name' => 'country.mmdb',
            'type' => 'country',
        ];
    }
}
