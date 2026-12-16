<?php
declare(strict_types=1);

final class YandexDirectConfig
{
    private const SECTION = 'yandex_direct';

    public static function fallbackToken(): string
    {
        return trim((string)Config::get(self::SECTION, 'access_token', ''));
    }

    public static function sandbox(): bool
    {
        return (int)Config::get(self::SECTION, 'sandbox', 0) === 1;
    }

    public static function reportsUrl(): string
    {
        return self::sandbox()
            ? 'https://api-sandbox.direct.yandex.com/json/v5/reports'
            : 'https://api.direct.yandex.com/json/v5/reports';
    }

    public static function syncMonths(): int
    {
        return max(1, min(12, (int)Config::get(self::SECTION, 'sync_months', 3)));
    }

    public static function cronEnabled(): bool
    {
        return (int)Config::get(self::SECTION, 'cron_enabled', 1) === 1;
    }

    /** Encrypt a secret with a key derived from salts.site (AES-256-GCM; plain base64 fallback without openssl). */
    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        if (!function_exists('openssl_encrypt')) {
            return 'p1:' . base64_encode($plain);
        }
        $key = hash('sha256', 'yandex_direct|' . (string)Config::get('salts', 'site', 'freesaas'), true);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            return 'p1:' . base64_encode($plain);
        }
        return 'g1:' . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $stored): string
    {
        $stored = trim($stored);
        if ($stored === '') {
            return '';
        }
        if (strpos($stored, 'p1:') === 0) {
            return (string)base64_decode(substr($stored, 3), true);
        }
        if (strpos($stored, 'g1:') !== 0 || !function_exists('openssl_decrypt')) {
            return '';
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            return '';
        }
        $key = hash('sha256', 'yandex_direct|' . (string)Config::get('salts', 'site', 'freesaas'), true);
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? '' : $plain;
    }
}
