<?php
declare(strict_types=1);

/** cfg/modules/banks.ini helpers. */
final class BanksConfig
{
    /**
     * Legacy OAuth ids. Empty: live ids come from enabled type=bank plugins.
     *
     * @var list<string>
     */
    public const PROVIDERS = [];

    /**
     * Legacy file ids after remap. Empty: live ids come from enabled file plugins.
     *
     * @var list<string>
     */
    public const FILE_PROVIDERS = [];

    /** @var list<string> */
    public const UNVERIFIED_PROVIDERS = [];

    /** Old → new file provider ids (tx_map / connections migrator). */
    public const FILE_PROVIDER_REMAP = [
        'psb_card' => 'card_csv',
        'tochka_csv' => 'bank_csv',
    ];

    /**
     * Read cfg key: prefer owning bank-plugin ini (one-release fallback to banks.ini).
     *
     * @param mixed $default
     * @return mixed
     */
    public static function get(string $key, $default = '')
    {
        $plugin = self::pluginSectionForKey($key);
        if ($plugin !== '') {
            $v = Config::get($plugin, $key, null);
            if ($v !== null && $v !== '') {
                return $v;
            }
        }
        return Config::get('banks', $key, $default);
    }

    /**
     * Write a cfg key. Plugin keys go to the plugin ini once that file exists;
     * otherwise they stay in banks.ini, which get() still reads.
     *
     * @param mixed $value
     */
    public static function set(string $key, $value): void
    {
        Config::set(self::writeSectionForKey($key), $key, $value);
    }

    /** Section that owns writes of this key: plugin ini if it already has keys, else banks. */
    public static function writeSectionForKey(string $key): string
    {
        $plugin = self::pluginSectionForKey($key);
        if ($plugin !== '' && Config::section($plugin) !== []) {
            return $plugin;
        }
        return 'banks';
    }

    /** Map ini key prefix → plugin module id (empty = hub-only). */
    public static function pluginSectionForKey(string $key): string
    {
        if (class_exists('BankProviders', false)) {
            return BankProviders::moduleForKey($key);
        }
        return '';
    }

    public static function defaultMoveTypeId(): int
    {
        return max(0, (int)self::get('default_move_type_id', 0));
    }

    /**
     * Optional PCRE against bank purpose: match → do not create a new ledger move
     * (still try unique same-amount link; otherwise acknowledge in tx_map without DPS).
     * Empty = create moves for all unmatched rows.
     */
    public static function fileSkipPurposeRegex(): string
    {
        return trim((string)self::get('file_skip_purpose_regex', ''));
    }

    /** Validate and return pattern, or '' if empty/invalid. */
    public static function fileSkipPurposeRegexSafe(): string
    {
        $raw = self::fileSkipPurposeRegex();
        if ($raw === '') {
            return '';
        }
        // Delimiter-free: wrap as /…/u if user pasted bare pattern.
        $pattern = $raw;
        if ($pattern[0] !== '/') {
            $pattern = '/' . str_replace('/', '\\/', $pattern) . '/u';
        }
        set_error_handler(static function (): bool {
            return true;
        });
        $ok = @preg_match($pattern, '') !== false;
        restore_error_handler();
        return $ok ? $pattern : '';
    }

    /** Cron banks.sync: when false, handler no-ops. */
    public static function autoSyncEnabled(): bool
    {
        $raw = strtolower(trim((string)self::get('auto_sync_enabled', '1')));
        return !in_array($raw, ['0', 'false', 'off', 'no', ''], true);
    }

    /** Days back for cron date_from (inclusive window ending today). */
    public static function autoSyncLookbackDays(): int
    {
        return max(1, min(90, (int)self::get('auto_sync_lookback_days', 2)));
    }

    /**
     * Last cron state for banks.sync (for UI).
     *
     * @return array{job_id:string,enabled:int,last_status:string,last_message:string,last_finished_at:int,every:?int}|null
     */
    public static function autoSyncCronStatus(): ?array
    {
        if (!class_exists('Cron', false) || !Cron::tablesReady()) {
            return null;
        }
        foreach (Cron::catalogWithState() as $row) {
            if ((string)($row['job_id'] ?? '') !== 'banks.sync') {
                continue;
            }
            return [
                'job_id' => 'banks.sync',
                'enabled' => (int)($row['enabled'] ?? 1),
                'last_status' => (string)($row['last_status'] ?? ''),
                'last_message' => (string)($row['last_message'] ?? ''),
                'last_finished_at' => (int)($row['last_finished_at'] ?? 0),
                'every' => isset($row['every']) ? (int)$row['every'] : null,
            ];
        }
        return null;
    }

    public static function workerTokenConfigured(): bool
    {
        $t = trim((string)self::get('worker_token', ''));
        return $t !== '' && $t !== 'CHANGE_ME';
    }

    public static function workerToken(): string
    {
        return trim((string)self::get('worker_token', ''));
    }

    /**
     * @return array{
     *   client_id:string,client_secret:string,redirect_uri:string,scope:string,
     *   auth_base:string,token_url:string,api_base:string,sandbox:bool
     * }
     */
    public static function providerCreds(string $provider): array
    {
        $p = self::normalizeProvider($provider);
        if ($p === '') {
            throw new InvalidArgumentException(t('banks.err.provider'));
        }
        if (class_exists('BankProviders', false)) {
            $meta = BankProviders::meta($p);
            $fn = is_array($meta) ? ($meta['creds'] ?? null) : null;
            if (is_callable($fn)) {
                $creds = $fn();
                if (is_array($creds)) {
                    return self::withAutoRedirect($p, [
                        'client_id' => trim((string)($creds['client_id'] ?? '')),
                        'client_secret' => trim((string)($creds['client_secret'] ?? '')),
                        'redirect_uri' => trim((string)($creds['redirect_uri'] ?? '')),
                        'scope' => trim((string)($creds['scope'] ?? '')),
                        'auth_base' => rtrim(trim((string)($creds['auth_base'] ?? '')), '/'),
                        'token_url' => trim((string)($creds['token_url'] ?? '')),
                        'api_base' => rtrim(trim((string)($creds['api_base'] ?? '')), '/'),
                        'sandbox' => !empty($creds['sandbox']),
                    ]);
                }
            }
        }
        return self::genericOauthCreds($p);
    }

    /**
     * Default OAuth creds from `{provider}_*` ini keys.
     *
     * @param array{scope?:string,auth_base?:string,token_url?:string,api_base?:string} $defaults
     * @return array{client_id:string,client_secret:string,redirect_uri:string,scope:string,auth_base:string,token_url:string,api_base:string,sandbox:bool}
     */
    public static function genericOauthCreds(string $provider, array $defaults = []): array
    {
        $p = strtolower(trim($provider));
        $sandboxKey = $p . '_sandbox';
        return self::withAutoRedirect($p, [
            'client_id' => trim((string)self::get($p . '_client_id', '')),
            'client_secret' => trim((string)self::get($p . '_client_secret', '')),
            'redirect_uri' => trim((string)self::get($p . '_redirect_uri', '')),
            'scope' => trim((string)self::get($p . '_scope', (string)($defaults['scope'] ?? ''))),
            'auth_base' => rtrim(trim((string)self::get($p . '_auth_base', (string)($defaults['auth_base'] ?? ''))), '/'),
            'token_url' => trim((string)self::get($p . '_token_url', (string)($defaults['token_url'] ?? ''))),
            'api_base' => rtrim(trim((string)self::get($p . '_api_base', (string)($defaults['api_base'] ?? ''))), '/'),
            'sandbox' => (int)self::get($sandboxKey, 0) === 1,
        ]);
    }

    /**
     * @param array{client_id:string,client_secret:string,redirect_uri:string,scope:string,auth_base:string,token_url:string,api_base:string,sandbox:bool} $creds
     * @return array{client_id:string,client_secret:string,redirect_uri:string,scope:string,auth_base:string,token_url:string,api_base:string,sandbox:bool}
     */
    public static function withAutoRedirect(string $provider, array $creds): array
    {
        if (trim($creds['redirect_uri']) === '') {
            $creds['redirect_uri'] = self::oauthRedirectUri($provider);
        }
        return $creds;
    }

    /** @return list<string> */
    public static function oauthProviders(): array
    {
        if (class_exists('BankProviders', false)) {
            $ids = BankProviders::ids('oauth');
            if ($ids !== []) {
                return $ids;
            }
        }
        return self::PROVIDERS;
    }

    /** @return list<string> */
    public static function fileProviders(): array
    {
        if (class_exists('BankProviders', false)) {
            $ids = BankProviders::ids('file');
            if ($ids !== []) {
                return $ids;
            }
        }
        if (class_exists('BankStatementFormats', false)) {
            $ids = BankStatementFormats::ids();
            if ($ids !== []) {
                return $ids;
            }
        }
        return self::FILE_PROVIDERS;
    }

    /** All known provider ids (oauth + file). */
    public static function allProviderIds(): array
    {
        return array_values(array_unique(array_merge(self::oauthProviders(), self::fileProviders())));
    }

    public static function isFileProvider(string $provider): bool
    {
        $p = self::normalizeProvider($provider);
        if ($p === '') {
            return false;
        }
        if (class_exists('BankProviders', false) && BankProviders::has($p)) {
            return BankProviders::isFile($p);
        }
        return in_array($p, self::fileProviders(), true);
    }

    /** Map legacy file provider id to current. */
    public static function remapProviderId(string $provider): string
    {
        $p = strtolower(trim($provider));
        return self::FILE_PROVIDER_REMAP[$p] ?? $p;
    }

    public static function providerConfigured(string $provider): bool
    {
        $p = self::normalizeProvider($provider);
        if ($p === '') {
            return false;
        }
        if (self::isFileProvider($p)) {
            return true;
        }
        $configured = false;
        if (class_exists('BankProviders', false)) {
            $meta = BankProviders::meta($p);
            $fn = is_array($meta) ? ($meta['configured'] ?? null) : null;
            if (is_callable($fn)) {
                $configured = (bool)$fn();
            }
        }
        if (!$configured) {
            $c = self::providerCreds($p);
            $configured = $c['client_id'] !== '' && $c['client_secret'] !== '' && $c['redirect_uri'] !== '';
        }
        if (class_exists('EventBus', false)) {
            $payload = EventBus::emit('banks.provider.configured', [
                'provider' => $p,
                'configured' => $configured,
            ]);
            if (!empty($payload['configured'])) {
                $configured = true;
            }
        }
        return $configured;
    }

    public static function normalizeProvider(string $provider): string
    {
        $p = self::remapProviderId($provider);
        if ($p === '') {
            return '';
        }
        if (class_exists('BankProviders', false) && BankProviders::has($p)) {
            return $p;
        }
        // Registered formats count as providers for file-link.
        if (class_exists('BankStatementFormats', false) && BankStatementFormats::has($p)) {
            return $p;
        }
        return '';
    }

    public static function providerLabel(string $provider): string
    {
        $raw = strtolower(trim($provider));
        $p = self::normalizeProvider($provider);
        if ($p !== '' && class_exists('BankProviders', false) && BankProviders::has($p)) {
            return BankProviders::label($p);
        }
        if ($p !== '') {
            $key = 'banks.provider.' . $p;
            $label = t($key);
            if ($label !== $key) {
                return $label;
            }
        }
        if ($raw !== '') {
            $key = 'banks.provider.' . $raw;
            $label = t($key);
            if ($label !== $key) {
                return $label;
            }
        }
        return $provider !== '' ? $provider : $p;
    }

    public static function providerVerified(string $provider): bool
    {
        $p = self::normalizeProvider($provider);
        if ($p === '') {
            return true;
        }
        if (class_exists('BankProviders', false)) {
            $m = BankProviders::meta($p);
            if ($m !== null) {
                return empty($m['unverified']);
            }
        }
        return true;
    }

    /**
     * Cabinets / docs where staff obtain tokens and OAuth apps.
     * @return list<array{url:string,label_key:string}>
     */
    public static function portalLinks(string $provider): array
    {
        $p = self::normalizeProvider($provider);
        if ($p === '' || !class_exists('BankProviders', false)) {
            return [];
        }
        return BankProviders::portalLinks($p);
    }

    /** HTML list of external portal links for a provider. */
    public static function portalLinksHtml(string $provider): string
    {
        $links = self::portalLinks($provider);
        if ($links === []) {
            return '';
        }
        $items = '';
        foreach ($links as $link) {
            $items .= '<li><a class="banks-portal-link" href="' . e($link['url']) . '" target="_blank" rel="noopener noreferrer">'
                . e(t($link['label_key'])) . '</a></li>';
        }
        return '<div class="banks-portal-links">'
            . '<div class="muted banks-portal-where">' . e(t('banks.portal.where')) . '</div>'
            . '<ul>' . $items . '</ul></div>';
    }

    /** Absolute OAuth callback for this instance + provider. */
    public static function oauthRedirectUri(string $provider): string
    {
        $p = self::normalizeProvider($provider);
        if ($p === '') {
            return '';
        }
        $origin = class_exists('DbTools', false)
            ? DbTools::publicOrigin()
            : '';
        if ($origin === '') {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
            $host = (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '');
            if (strpos($host, ',') !== false) {
                $host = trim(explode(',', $host, 2)[0]);
            }
            $origin = $host !== '' ? (($https ? 'https' : 'http') . '://' . $host) : '';
        }
        if ($origin === '') {
            return '';
        }
        return rtrim($origin, '/') . '/banks/oauth/' . $p . '/callback';
    }

    /** Effective redirect URI: saved value or auto-generated for this host. */
    public static function effectiveRedirectUri(string $provider): string
    {
        $p = self::normalizeProvider($provider);
        if ($p === '') {
            return '';
        }
        $saved = trim((string)self::get($p . '_redirect_uri', ''));
        if ($saved !== '') {
            return $saved;
        }
        return self::oauthRedirectUri($p);
    }

    /**
     * Optional client TLS for Alfa sandbox / H2H (paths on disk, outside web root).
     *
     * @return array{mtls_cert?:string,mtls_key?:string,mtls_pass?:string,mtls_ca?:string}
     */
    public static function mtlsOpts(string $provider): array
    {
        $p = self::normalizeProvider($provider);
        if ($p === '') {
            return [];
        }
        $cert = trim((string)self::get($p . '_mtls_cert', ''));
        if ($cert === '') {
            return [];
        }
        $out = ['mtls_cert' => $cert];
        $key = trim((string)self::get($p . '_mtls_key', ''));
        if ($key !== '') {
            $out['mtls_key'] = $key;
        }
        $pass = trim((string)self::get($p . '_mtls_pass', ''));
        if ($pass !== '') {
            $out['mtls_pass'] = $pass;
        }
        $ca = trim((string)self::get($p . '_mtls_ca', ''));
        if ($ca !== '') {
            $out['mtls_ca'] = $ca;
        }
        return $out;
    }

    /** Keys editable on /banks/settings (secrets kept if post empty). */
    public static function settingsKeys(): array
    {
        $hub = [
            'default_move_type_id',
            'file_skip_purpose_regex',
            'classify_rules_json',
            'auto_sync_enabled',
            'auto_sync_lookback_days',
            'worker_token',
        ];
        $plugin = class_exists('BankProviders', false) ? BankProviders::settingsKeys() : [];
        return array_values(array_unique(array_merge($hub, $plugin)));
    }

    /** @return list<string> secret keys — empty post keeps previous */
    public static function secretKeys(): array
    {
        $plugin = class_exists('BankProviders', false) ? BankProviders::secretKeys() : [];
        return array_values(array_unique(array_merge(['worker_token'], $plugin)));
    }

    /** @return list<string> */
    public static function checkboxKeys(): array
    {
        $plugin = class_exists('BankProviders', false) ? BankProviders::checkboxKeys() : [];
        return array_values(array_unique(array_merge(['auto_sync_enabled'], $plugin)));
    }

    /** @return array<string,string> */
    public static function formValues(): array
    {
        $out = [];
        foreach (self::settingsKeys() as $key) {
            if ($key === 'auto_sync_enabled') {
                $out[$key] = self::autoSyncEnabled() ? '1' : '0';
                continue;
            }
            if ($key === 'auto_sync_lookback_days') {
                $out[$key] = (string)self::autoSyncLookbackDays();
                continue;
            }
            if ($key === 'classify_rules_json') {
                $raw = trim((string)self::get($key, ''));
                if ($raw === '') {
                    $out[$key] = '';
                    continue;
                }
                $decoded = json_decode($raw, true);
                $out[$key] = is_array($decoded)
                    ? (string)json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                    : $raw;
                continue;
            }
            if (in_array($key, self::checkboxKeys(), true) && $key !== 'auto_sync_enabled') {
                $out[$key] = (int)self::get($key, 0) === 1 ? '1' : '0';
                continue;
            }
            $val = (string)self::get($key, '');
            if (in_array($key, self::secretKeys(), true)) {
                $out[$key] = '';
                $out[$key . '_masked'] = self::maskSecret($val);
                $out[$key . '_set'] = $val !== '' && $val !== 'CHANGE_ME' ? '1' : '0';
            } else {
                $out[$key] = $val;
            }
        }
        // Expose mTLS paths for agents (read-only; write via cert upload).
        foreach (self::oauthProviders() as $p) {
            foreach (['cert', 'key', 'ca'] as $kind) {
                $mk = $p . '_mtls_' . $kind;
                $path = (string)self::get($mk, '');
                if ($path !== '') {
                    $out[$mk] = $path;
                }
            }
        }
        // Prefill empty redirect URIs from current instance host (HTTPS on prod).
        foreach (self::oauthProviders() as $p) {
            $rk = $p . '_redirect_uri';
            if (!array_key_exists($rk, $out)) {
                continue;
            }
            $suggested = self::oauthRedirectUri($p);
            $out[$rk . '_suggested'] = $suggested;
            if (trim((string)$out[$rk]) === '' && $suggested !== '') {
                $out[$rk] = $suggested;
            }
        }
        return $out;
    }

    /** @return list<string> */
    public static function settingsTabIds(): array
    {
        return array_merge(['common'], self::oauthProviders());
    }

    /** Resolve ?tab= / POST banks_settings_tab; empty → common. */
    public static function resolveSettingsTab(?string $tab = null): string
    {
        $raw = strtolower(trim((string)($tab ?? '')));
        if ($raw === '' || $raw === 'common') {
            return 'common';
        }
        $p = self::normalizeProvider($raw);
        return $p !== '' ? $p : 'common';
    }

    /** @return list<string> */
    public static function settingsKeysForTab(string $tab): array
    {
        $tab = self::resolveSettingsTab($tab);
        if ($tab === 'common') {
            return [
                'default_move_type_id',
                'file_skip_purpose_regex',
                'classify_rules_json',
                'auto_sync_enabled',
                'auto_sync_lookback_days',
                'worker_token',
            ];
        }
        $all = self::settingsKeys();
        $prefix = $tab . '_';
        $out = [];
        foreach ($all as $key) {
            if (strpos($key, $prefix) === 0) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $post
     * @param bool $partial When true (agent JSON), only keys present in $post are written —
     *                      avoids wiping client_id/scope on a narrow patch.
     * @param string|null $tab When set (UI tab save), only that tab's keys are written;
     *                         checkboxes in the tab treat missing as off.
     */
    public static function saveFromPost(array $post, bool $partial = false, ?string $tab = null): void
    {
        if (class_exists('EventBus', false)) {
            EventBus::emit('banks.settings.save', [
                'post' => $post,
                'tab' => $tab,
                'partial' => $partial,
            ]);
        }
        $keys = self::settingsKeys();
        if ($tab !== null && $tab !== '') {
            $keys = self::settingsKeysForTab($tab);
            $partial = false; // tab form: write all tab keys; secrets still keep-if-empty
        }
        foreach ($keys as $key) {
            if ($partial && !array_key_exists($key, $post)) {
                continue;
            }
            if (in_array($key, self::secretKeys(), true)) {
                $incoming = trim((string)($post[$key] ?? ''));
                if ($incoming !== '') {
                    self::set($key, $incoming);
                }
                continue;
            }
            if (in_array($key, self::checkboxKeys(), true)) {
                self::set($key, !empty($post[$key]) ? '1' : '0');
                continue;
            }
            if ($key === 'default_move_type_id') {
                self::set($key, (string)max(0, (int)($post[$key] ?? 0)));
                continue;
            }
            if ($key === 'file_skip_purpose_regex') {
                $raw = trim((string)($post[$key] ?? ''));
                if ($raw !== '') {
                    $test = $raw[0] !== '/' ? ('/' . str_replace('/', '\\/', $raw) . '/u') : $raw;
                    set_error_handler(static function (): bool {
                        return true;
                    });
                    $ok = @preg_match($test, '') !== false;
                    restore_error_handler();
                    if (!$ok) {
                        throw new InvalidArgumentException(t('banks.import.err.bad_regex'));
                    }
                }
                self::set($key, $raw);
                continue;
            }
            if ($key === 'classify_rules_json') {
                $raw = trim((string)($post[$key] ?? ''));
                if ($raw === '') {
                    self::set($key, '');
                    continue;
                }
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    throw new InvalidArgumentException(t('banks.settings.classify_rules_err'));
                }
                // Normalize to compact JSON array (rules engine expects a list).
                if ($decoded !== [] && array_keys($decoded) !== range(0, count($decoded) - 1)) {
                    $decoded = array_values($decoded);
                }
                self::set($key, json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                continue;
            }
            if ($key === 'auto_sync_lookback_days') {
                self::set($key, (string)max(1, min(90, (int)($post[$key] ?? 2))));
                continue;
            }
            $val = trim((string)($post[$key] ?? ''));
            // Provider base/token endpoints are fetched with credentials — never allow internal targets.
            if (preg_match('#(_auth_base|_api_base|_token_url|_base_url)$#', $key) === 1 && $val !== ''
                && empty(SafeHttp::validateOutboundUrl($val, true)['ok'])
            ) {
                throw new InvalidArgumentException(t('banks.settings.err_url'));
            }
            // If redirect left blank, persist auto URL for this host.
            if (substr($key, -13) === '_redirect_uri' && $val === '') {
                $provider = substr($key, 0, -13);
                $val = self::oauthRedirectUri($provider);
            }
            self::set($key, $val);
        }
    }

    private static function maskSecret(string $value): string
    {
        $value = trim($value);
        if ($value === '' || $value === 'CHANGE_ME') {
            return '—';
        }
        if (mb_strlen($value) <= 8) {
            return '••••';
        }
        return mb_substr($value, 0, 4) . '…' . mb_substr($value, -4);
    }
}
