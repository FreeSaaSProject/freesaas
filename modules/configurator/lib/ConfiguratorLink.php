<?php
declare(strict_types=1);

/**
 * Personal link to a deal's configuration. Nothing is stored: the token is the deal id, the
 * link generation and a signature. Raising the generation (`ConfiguratorStore::rotate`)
 * kills every link sent before.
 */
final class ConfiguratorLink
{
    public static function available(): bool
    {
        return self::key() !== '';
    }

    public static function token(int $dealId, int $rev): string
    {
        if ($dealId < 1 || $rev < 1 || !self::available()) {
            return '';
        }

        return $dealId . '-' . $rev . '-' . self::sign($dealId, $rev);
    }

    /** @return int deal id, 0 when the token is wrong or outdated */
    public static function dealId(string $token): int
    {
        if (!self::available() || !preg_match('/^(\d{1,10})-(\d{1,6})-([a-f0-9]{32})$/', $token, $m)) {
            return 0;
        }
        $dealId = (int)$m[1];
        $rev = (int)$m[2];
        if (!hash_equals(self::sign($dealId, $rev), $m[3])) {
            return 0;
        }
        if (!ConfiguratorStore::dealExists($dealId) || ConfiguratorStore::rev($dealId) !== $rev) {
            return 0;
        }

        return $dealId;
    }

    public static function url(int $dealId): string
    {
        $token = self::token($dealId, ConfiguratorStore::rev($dealId));

        return $token === '' ? '' : self::origin() . '/configurator/d/' . $token;
    }

    private static function sign(int $dealId, int $rev): string
    {
        return substr(hash_hmac('sha256', $dealId . ':' . $rev, self::key()), 0, 32);
    }

    private static function key(): string
    {
        $salt = (string)Config::get('salts', 'site', '');

        return strlen($salt) < 8 ? '' : hash('sha256', 'configurator.link|' . $salt);
    }

    /** Public address a client opens: a storefront host when there is one, else this instance. */
    private static function origin(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $self = !empty($_SERVER['HTTP_HOST']) ? ($https ? 'https://' : 'http://') . (string)$_SERVER['HTTP_HOST'] : '';
        if ($self !== '' && class_exists('AppRuntime', false) && AppRuntime::isStorefront()) {
            return $self;
        }
        if (ConfiguratorSchema::hostReady()) {
            $st = Database::pdo()->query(
                "SELECT host FROM base_site_hosts
                 WHERE enabled = 1 AND configurator = 1 AND host <> '' AND host <> 'localhost'" . ConfiguratorHosts::storefrontSql() . "
                 ORDER BY is_default DESC, id ASC LIMIT 1"
            );
            $host = $st ? trim((string)$st->fetchColumn()) : '';
            if ($host !== '') {
                return 'https://' . $host;
            }
        }
        $base = rtrim((string)Config::get('app', 'base_url', ''), '/');

        return $base !== '' ? $base : $self;
    }
}
