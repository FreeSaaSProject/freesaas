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
        return self::cleanUrl((string)Config::get('configurator', 'consent_url', ''));
    }

    /**
     * Texts and extras of the request form. A site pack changes them through EventBus
     * `configurator.form.options`; without listeners the form keeps the short module texts.
     *
     * @return array{consent_text:string,consent_link:string,consent_url:string,
     *   marketing:array{text:string,link:string,url:string}|null,
     *   after_send:array{text:string,label:string,url:string}|null}
     */
    public static function formOptions(): array
    {
        $base = [
            'consent_text' => t('configurator.widget.consent'),
            'consent_link' => t('configurator.widget.consent_link'),
            'consent_url' => self::consentUrl(),
            'marketing' => null,
            'after_send' => null,
        ];
        $res = EventBus::emit('configurator.form.options', $base + ['host_id' => SitesHostContext::id()]);
        if (!is_array($res)) {
            return $base;
        }
        $out = $base;
        foreach (['consent_text', 'consent_link'] as $k) {
            $v = trim((string)($res[$k] ?? ''));
            $out[$k] = $v !== '' ? $v : $base[$k];
        }
        $out['consent_url'] = self::cleanUrl((string)($res['consent_url'] ?? ''));
        if (is_array($res['marketing'] ?? null) && trim((string)($res['marketing']['text'] ?? '')) !== '') {
            $out['marketing'] = [
                'text' => trim((string)$res['marketing']['text']),
                'link' => trim((string)($res['marketing']['link'] ?? '')),
                'url' => self::cleanUrl((string)($res['marketing']['url'] ?? '')),
            ];
        }
        if (is_array($res['after_send'] ?? null)) {
            $url = self::cleanUrl((string)($res['after_send']['url'] ?? ''));
            $label = trim((string)($res['after_send']['label'] ?? ''));
            if ($url !== '' && $label !== '') {
                $out['after_send'] = ['text' => trim((string)($res['after_send']['text'] ?? '')), 'label' => $label, 'url' => $url];
            }
        }

        return $out;
    }

    /** Absolute http(s) address or a path of this site; '' for anything else. */
    private static function cleanUrl(string $url): string
    {
        $url = trim($url);

        return preg_match('#^(https?://|/)[^\s"<>]*$#i', $url) ? $url : '';
    }

    public static function ratePerMinute(): int
    {
        return max(1, min(120, (int)Config::get('configurator', 'rate_per_minute', 6)));
    }

    /** Integrator configurator that takes the request. Empty = this site takes it. */
    public static function handoffUrl(): string
    {
        return ConfiguratorScope::handoffUrl((string)Config::get('configurator', 'handoff_url', ''));
    }
}
