<?php
declare(strict_types=1);

/**
 * Admin vs storefront role for the same FreeSaaS package.
 *
 * Resolution order:
 * 1. Constant FREESAAS_ROLE (set by site.php / index.php before bootstrap)
 * 2. Config app.storefront_hosts (comma list) contains HTTP_HOST → storefront
 * 3. Config app.role (admin|storefront)
 * 4. Default: admin
 */
final class AppRuntime
{
    public const ROLE_ADMIN = 'admin';
    public const ROLE_STOREFRONT = 'storefront';

    /** @var string|null */
    private static $role = null;

    public static function boot(): void
    {
        if (self::$role !== null) {
            return;
        }
        $raw = '';
        if (defined('FREESAAS_ROLE')) {
            $raw = (string)constant('FREESAAS_ROLE');
        } elseif (class_exists('Config', false)) {
            $raw = self::isConfiguredStorefrontHost()
                ? self::ROLE_STOREFRONT
                : (string)Config::get('app', 'role', self::ROLE_ADMIN);
        }
        self::$role = self::normalize($raw);
    }

    /**
     * HTTP_HOST listed in app.storefront_hosts (e.g. "example.com,www.example.com,en.example.com").
     * Lets a shared tree serve storefront domains without per-host .htaccess rules.
     */
    public static function isConfiguredStorefrontHost(?string $httpHost = null): bool
    {
        $list = trim((string)Config::get('app', 'storefront_hosts', ''));
        if ($list === '') {
            return false;
        }
        $host = strtolower(trim((string)($httpHost ?? ($_SERVER['HTTP_HOST'] ?? ''))));
        $host = rtrim(preg_replace('/:\d+$/', '', $host) ?? $host, '.');
        if ($host === '') {
            return false;
        }
        foreach (explode(',', $list) as $cand) {
            if (strtolower(trim($cand)) === $host) {
                return true;
            }
        }
        return false;
    }

    public static function role(): string
    {
        if (self::$role === null) {
            self::boot();
        }
        return self::$role ?? self::ROLE_ADMIN;
    }

    public static function isStorefront(): bool
    {
        return self::role() === self::ROLE_STOREFRONT;
    }

    public static function isAdmin(): bool
    {
        return self::role() === self::ROLE_ADMIN;
    }

    /** Public site host without scheme (for links / login redirect / media). */
    public static function publicHost(): string
    {
        $candidates = [(string)Config::get('app', 'public_host', '')];
        $candidates = self::hostCandidates('core.public_host.candidates', $candidates);

        $fallback = '';
        foreach ($candidates as $raw) {
            $host = self::normalizePublicHost($raw);
            if ($host === '') {
                continue;
            }
            if ($fallback === '') {
                $fallback = $host;
            }
            // Prefer a real public host over DB default localhost when admin is not on storefront.
            if (!self::isLoopbackHost($host)) {
                return $host;
            }
        }
        return $fallback;
    }

    private static function normalizePublicHost(string $host): string
    {
        $host = trim($host);
        if ($host === '') {
            return '';
        }
        $host = preg_replace('#^https?://#i', '', $host) ?? $host;
        $host = rtrim($host, '/');
        if (($p = strpos($host, '/')) !== false) {
            $host = substr($host, 0, $p);
        }
        // Strip port for comparison/use in media URLs.
        if (($c = strpos($host, ':')) !== false) {
            $host = substr($host, 0, $c);
        }
        return strtolower($host);
    }

    private static function isLoopbackHost(string $host): bool
    {
        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || $host === '0.0.0.0';
    }

    /** Admin host without scheme (storefront → staff login redirect). */
    public static function adminHost(): string
    {
        $candidates = [(string)Config::get('app', 'admin_host', '')];
        $candidates = self::hostCandidates('core.admin_host.candidates', $candidates);
        foreach ($candidates as $raw) {
            $host = preg_replace('#^https?://#i', '', trim((string)$raw)) ?? trim((string)$raw);
            $host = rtrim($host, '/');
            if ($host !== '') {
                return $host;
            }
        }
        return '';
    }

    /**
     * @param list<string> $candidates
     * @return list<string>
     */
    private static function hostCandidates(string $event, array $candidates): array
    {
        if (!class_exists('EventBus', false)) {
            return $candidates;
        }
        $payload = EventBus::emit($event, ['hosts' => $candidates]);
        if (!is_array($payload) || !is_array($payload['hosts'] ?? null)) {
            return $candidates;
        }
        $out = [];
        foreach ($payload['hosts'] as $host) {
            $out[] = (string)$host;
        }
        return $out;
    }

    public static function adminBaseUrl(): string
    {
        $host = self::adminHost();
        if ($host === '') {
            $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
            if (($p = strpos($host, ':')) !== false) {
                $host = substr($host, 0, $p);
            }
        }
        $host = preg_replace('#^https?://#i', '', $host) ?? $host;
        $host = rtrim($host, '/');
        if ($host === '') {
            return '';
        }
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $local = (bool)preg_match('/^(localhost|127\.|.*\.(local|hm|test))$/i', $host)
            || strpos($host, 'dev') !== false;
        $scheme = ($https || !$local) ? 'https' : 'http';

        return $scheme . '://' . $host;
    }

    /** Absolute admin UI URL for a path (e.g. /wellness/food-diary). */
    public static function adminUrl(string $path = '/'): string
    {
        $path = trim($path);
        if ($path === '') {
            $path = '/';
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        $base = self::adminBaseUrl();
        if ($base === '') {
            return $path;
        }

        return $base . $path;
    }

    private static function normalize(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if ($raw === self::ROLE_STOREFRONT || $raw === 'site' || $raw === 'public') {
            return self::ROLE_STOREFRONT;
        }
        return self::ROLE_ADMIN;
    }
}
