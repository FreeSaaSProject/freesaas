<?php
declare(strict_types=1);

final class YandexMapsConfig
{
    private const SECTION = 'yandex_maps';

    public static function mode(): string
    {
        $m = strtolower(trim((string)Config::get(self::SECTION, 'mode', 'stub')));
        return $m === 'live' ? 'live' : 'stub';
    }

    public static function isLive(): bool
    {
        return self::mode() === 'live';
    }

    public static function storefrontUrl(): string
    {
        $url = rtrim(trim((string)Config::get(self::SECTION, 'storefront_url', '')), '/');
        if ($url !== '') {
            return $url;
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        return $scheme . '://' . $host;
    }

    public static function feedToken(): string
    {
        return trim((string)Config::get(self::SECTION, 'feed_token', ''));
    }

    public static function currency(): string
    {
        $c = strtoupper(trim((string)Config::get(self::SECTION, 'currency', 'RUB')));
        return $c !== '' ? $c : 'RUB';
    }

    public static function apiBaseUrl(): string
    {
        return rtrim(trim((string)Config::get(self::SECTION, 'api_base_url', 'https://api.business.yandex.ru')), '/');
    }

    public static function oauthToken(): string
    {
        return trim((string)Config::get(self::SECTION, 'oauth_token', ''));
    }

    public static function webhookSecret(): string
    {
        return trim((string)Config::get(self::SECTION, 'webhook_secret', ''));
    }

    public static function horizonDays(): int
    {
        return max(1, min(60, (int)Config::get(self::SECTION, 'horizon_days', 14)));
    }

    public static function cronEnabled(): bool
    {
        return (int)Config::get(self::SECTION, 'cron_enabled', 0) === 1;
    }

    public static function feedUrl(int $branchId = 0): string
    {
        $q = [];
        if ($branchId > 0) {
            $q['branch_id'] = (string)$branchId;
        }
        if (self::feedToken() !== '') {
            $q['token'] = self::feedToken();
        }
        $qs = $q !== [] ? ('?' . http_build_query($q)) : '';
        return self::storefrontUrl() . '/yandex-maps/feed.xml' . $qs;
    }

    public static function bookingUrl(int $branchId = 0, int $productId = 0, string $override = ''): string
    {
        if (trim($override) !== '') {
            return trim($override);
        }
        $q = [
            'utm_source' => 'yandex_maps',
            'utm_medium' => 'maps',
        ];
        if ($branchId > 0) {
            $q['branch_id'] = (string)$branchId;
        }
        if ($productId > 0) {
            $q['product_id'] = (string)$productId;
        }
        return self::storefrontUrl() . '/cart?' . http_build_query($q);
    }

    public static function save(array $data): void
    {
        $mode = (($data['mode'] ?? 'stub') === 'live') ? 'live' : 'stub';
        Config::set(self::SECTION, 'mode', $mode);
        Config::set(self::SECTION, 'storefront_url', rtrim(trim((string)($data['storefront_url'] ?? '')), '/'));
        Config::set(self::SECTION, 'feed_token', trim((string)($data['feed_token'] ?? '')));
        Config::set(self::SECTION, 'currency', strtoupper(trim((string)($data['currency'] ?? 'RUB'))) ?: 'RUB');
        Config::set(self::SECTION, 'api_base_url', rtrim(trim((string)($data['api_base_url'] ?? 'https://api.business.yandex.ru')), '/'));
        if (isset($data['oauth_token']) && trim((string)$data['oauth_token']) !== '') {
            Config::set(self::SECTION, 'oauth_token', trim((string)$data['oauth_token']));
        }
        if (isset($data['webhook_secret']) && trim((string)$data['webhook_secret']) !== '') {
            Config::set(self::SECTION, 'webhook_secret', trim((string)$data['webhook_secret']));
        }
        Config::set(self::SECTION, 'horizon_days', (string)max(1, min(60, (int)($data['horizon_days'] ?? 14))));
        Config::set(self::SECTION, 'cron_enabled', !empty($data['cron_enabled']) ? '1' : '0');
    }

    public static function maskedSummary(): array
    {
        return [
            'mode' => self::mode(),
            'storefront_url' => self::storefrontUrl(),
            'feed_token_set' => self::feedToken() !== '',
            'currency' => self::currency(),
            'api_base_url' => self::apiBaseUrl(),
            'oauth_token_set' => self::oauthToken() !== '',
            'webhook_secret_set' => self::webhookSecret() !== '',
            'horizon_days' => self::horizonDays(),
            'cron_enabled' => self::cronEnabled(),
        ];
    }
}
