<?php
declare(strict_types=1);

/**
 * Per-host switch of the public widget (`base_site_hosts.configurator`) and module settings.
 * The column is read and written here: the hosts repository of `sites` keeps a fixed list.
 */
final class ConfiguratorHosts
{
    /** @var array<int,bool> */
    private static array $cache = [];

    /** SQL tail that keeps storefront hosts only (installs older than the `kind` column have no external hosts). */
    public static function storefrontSql(): string
    {
        return Database::columnExists('base_site_hosts', 'kind') ? " AND kind = 'storefront'" : '';
    }

    public static function enabled(int $hostId): bool
    {
        if ($hostId < 1) {
            return false;
        }
        if (isset(self::$cache[$hostId])) {
            return self::$cache[$hostId];
        }
        $on = false;
        if (ConfiguratorSchema::hostReady()) {
            // An external host only registers a domain: its pages are not served from here.
            $st = Database::pdo()->prepare(
                'SELECT configurator FROM base_site_hosts WHERE id = ? AND enabled = 1' . self::storefrontSql() . ' LIMIT 1'
            );
            $st->execute([$hostId]);
            $on = (int)$st->fetchColumn() === 1;
        }

        return self::$cache[$hostId] = $on;
    }

    /** Raw flag for the host edit form (a disabled host may still carry it). */
    public static function flag(int $hostId): bool
    {
        if ($hostId < 1 || !ConfiguratorSchema::hostReady()) {
            return false;
        }
        $st = Database::pdo()->prepare('SELECT configurator FROM base_site_hosts WHERE id = ? LIMIT 1');
        $st->execute([$hostId]);

        return (int)$st->fetchColumn() === 1;
    }

    public static function set(int $hostId, bool $on): void
    {
        if ($hostId < 1 || !ConfiguratorSchema::hostReady()) {
            return;
        }
        $st = Database::pdo()->prepare('UPDATE base_site_hosts SET configurator = ? WHERE id = ?');
        $st->execute([$on ? 1 : 0, $hostId]);
        unset(self::$cache[$hostId]);
    }

    /** The widget may be shown on the storefront host serving this request. */
    public static function currentEnabled(): bool
    {
        if (!class_exists('AppRuntime', false) || !AppRuntime::isStorefront() || !class_exists('SitesHostContext', false)) {
            return false;
        }

        return self::enabled(SitesHostContext::id());
    }

    public static function consentUrl(): string
    {
        $url = trim((string)Config::get('configurator', 'consent_url', ''));

        return preg_match('#^(https?://|/)[^\s"<>]*$#i', $url) ? $url : '';
    }

    public static function ratePerMinute(): int
    {
        return max(1, min(120, (int)Config::get('configurator', 'rate_per_minute', 6)));
    }
}
