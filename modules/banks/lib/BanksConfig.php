<?php
declare(strict_types=1);

/** cfg/modules/banks.ini helpers. */
final class BanksConfig
{
    /**
     * Legacy OAuth ids (fallback before plugins register). Prefer {@see oauthProviders()}.
     *
     * @var list<string>
     */
    public const PROVIDERS = [
        'tochka',
        'alfa_ul',
        'alfa_fl',
        'tbank_ul',
        'tbank_fl',
        'sber_ul',
        'sber_fl',
    ];

    /**
     * Legacy file ids after remap (card_csv / bank_csv). Prefer {@see fileProviders()}.
     *
     * @var list<string>
     */
    public const FILE_PROVIDERS = [
        '1c_client_bank',
        'bank_csv',
        'card_csv',
    ];

    /** @var list<string> */
    public const UNVERIFIED_PROVIDERS = [
        'alfa_fl',
        'tbank_ul',
        'tbank_fl',
        'sber_ul',
        'sber_fl',
    ];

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

    /** Map ini key prefix → plugin module id (empty = hub-only). */
    public static function pluginSectionForKey(string $key): string
    {
        $k = strtolower(trim($key));
        $map = [
            'tochka_' => 'banks_tochka',
            'alfa_ul_' => 'banks_alfa_ul',
            'alfa_fl_' => 'banks_alfa_fl',
            'tbank_ul_' => 'banks_tbank_ul',
            'tbank_fl_' => 'banks_tbank_fl',
            'sber_ul_' => 'banks_sber_ul',
            'sber_fl_' => 'banks_sber_fl',
        ];
        foreach ($map as $prefix => $mod) {
            if (str_starts_with($k, $prefix)) {
                return $mod;
            }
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

        if ($p === 'tochka') {
            $creds = [
                'client_id' => trim((string)self::get('tochka_client_id', '')),
                'client_secret' => trim((string)self::get('tochka_client_secret', '')),
                'redirect_uri' => trim((string)self::get('tochka_redirect_uri', '')),
                'scope' => trim((string)self::get('tochka_scope', 'accounts balances customers statements')),
                'auth_base' => rtrim(trim((string)self::get('tochka_auth_base', 'https://enter.tochka.com')), '/'),
                'token_url' => rtrim(trim((string)self::get('tochka_auth_base', 'https://enter.tochka.com')), '/') . '/connect/token',
                'api_base' => rtrim(trim((string)self::get('tochka_api_base', 'https://enter.tochka.com/uapi')), '/'),
                'sandbox' => (int)self::get('tochka_sandbox', 0) === 1,
            ];
            return self::withAutoRedirect($p, $creds);
        }

        if ($p === 'alfa_ul' || $p === 'alfa_fl') {
            $prefix = $p;
            $sandbox = ($p === 'alfa_ul' && (int)self::get('alfa_ul_sandbox', 0) === 1)
                || ($p === 'alfa_fl' && (int)self::get('alfa_fl_sandbox', 0) === 1);
            $defaultScope = $p === 'alfa_fl'
                ? 'openid accounts operations-history'
                : 'openid customer transactions profile email';
            if ($sandbox) {
                $authBase = 'https://id-sandbox.alfabank.ru';
                $tokenUrl = 'https://sandbox.alfabank.ru/oidc/token';
                $apiBase = 'https://sandbox.alfabank.ru';
            } else {
                $authBase = rtrim(trim((string)self::get($prefix . '_auth_base', 'https://id.alfabank.ru')), '/')
                    ?: 'https://id.alfabank.ru';
                $tokenUrl = trim((string)self::get($prefix . '_token_url', 'https://baas.alfabank.ru/oidc/token'))
                    ?: 'https://baas.alfabank.ru/oidc/token';
                $apiBase = rtrim(trim((string)self::get($prefix . '_api_base', 'https://baas.alfabank.ru')), '/')
                    ?: 'https://baas.alfabank.ru';
            }
            return self::withAutoRedirect($p, [
                'client_id' => trim((string)self::get($prefix . '_client_id', '')),
                'client_secret' => trim((string)self::get($prefix . '_client_secret', '')),
                'redirect_uri' => trim((string)self::get($prefix . '_redirect_uri', '')),
                'scope' => trim((string)self::get($prefix . '_scope', $defaultScope)),
                'auth_base' => $authBase,
                'token_url' => $tokenUrl,
                'api_base' => $apiBase,
                'sandbox' => $sandbox,
            ]);
        }

        if ($p === 'tbank_ul' || $p === 'tbank_fl') {
            $prefix = $p;
            $defaultScope = $p === 'tbank_fl'
                ? 'opensme/individual/accounts/debit/get'
                : 'opensme/inn/0/kpp/0/bank-accounts/get opensme/inn/0/kpp/0/bank-statements/get';
            return self::withAutoRedirect($p, [
                'client_id' => trim((string)self::get($prefix . '_client_id', '')),
                'client_secret' => trim((string)self::get($prefix . '_client_secret', '')),
                'redirect_uri' => trim((string)self::get($prefix . '_redirect_uri', '')),
                'scope' => trim((string)self::get($prefix . '_scope', $defaultScope)),
                'auth_base' => rtrim(trim((string)self::get($prefix . '_auth_base', 'https://id.tbank.ru')), '/'),
                'token_url' => trim((string)self::get($prefix . '_token_url', 'https://id.tbank.ru/auth/token')),
                'api_base' => rtrim(trim((string)self::get($prefix . '_api_base', 'https://business.tbank.ru/openapi')), '/'),
                'sandbox' => false,
            ]);
        }

        if ($p === 'sber_ul') {
            return self::withAutoRedirect($p, [
                'client_id' => trim((string)self::get('sber_ul_client_id', '')),
                'client_secret' => trim((string)self::get('sber_ul_client_secret', '')),
                'redirect_uri' => trim((string)self::get('sber_ul_redirect_uri', '')),
                'scope' => trim((string)self::get(
                    'sber_ul_scope',
                    'openid GET_STATEMENT_ACCOUNT GET_CLIENT_ACCOUNTS'
                )),
                'auth_base' => rtrim(trim((string)self::get('sber_ul_auth_base', 'https://sbi.sberbank.ru:9443')), '/'),
                'token_url' => trim((string)self::get(
                    'sber_ul_token_url',
                    'https://fintech.sberbank.ru:9443/ic/sso/api/v2/oauth/token'
                )),
                'api_base' => rtrim(trim((string)self::get('sber_ul_api_base', 'https://fintech.sberbank.ru:9443')), '/'),
                'sandbox' => false,
            ]);
        }

        return self::withAutoRedirect($p, [
            'client_id' => trim((string)self::get('sber_fl_client_id', '')),
            'client_secret' => trim((string)self::get('sber_fl_client_secret', '')),
            'redirect_uri' => trim((string)self::get('sber_fl_redirect_uri', '')),
            'scope' => trim((string)self::get('sber_fl_scope', 'openid obru_accounts_pe')),
            'auth_base' => rtrim(trim((string)self::get('sber_fl_auth_base', '')), '/'),
            'token_url' => trim((string)self::get('sber_fl_token_url', '')),
            'api_base' => rtrim(trim((string)self::get('sber_fl_api_base', '')), '/'),
            'sandbox' => false,
        ]);
    }

    /**
     * @param array{client_id:string,client_secret:string,redirect_uri:string,scope:string,auth_base:string,token_url:string,api_base:string,sandbox:bool} $creds
     * @return array{client_id:string,client_secret:string,redirect_uri:string,scope:string,auth_base:string,token_url:string,api_base:string,sandbox:bool}
     */
    private static function withAutoRedirect(string $provider, array $creds): array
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
        if ($p === 'tochka' && (int)self::get('tochka_sandbox', 0) === 1) {
            return true;
        }
        if ($p === 'alfa_ul') {
            if (trim((string)self::get('alfa_ul_api_key', '')) !== '') {
                return true;
            }
            if ((int)self::get('alfa_ul_sandbox', 0) === 1) {
                $c = self::providerCreds($p);
                return $c['client_id'] !== '' && $c['client_secret'] !== '' && $c['redirect_uri'] !== '';
            }
        }
        if ($p === 'tbank_ul' && trim((string)self::get('tbank_ul_access_token', '')) !== '') {
            return true;
        }
        $c = self::providerCreds($p);
        if ($p === 'sber_fl') {
            return $c['client_id'] !== ''
                && $c['client_secret'] !== ''
                && $c['redirect_uri'] !== ''
                && $c['auth_base'] !== ''
                && $c['api_base'] !== ''
                && $c['token_url'] !== '';
        }
        return $c['client_id'] !== '' && $c['client_secret'] !== '' && $c['redirect_uri'] !== '';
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
        if (in_array($p, self::PROVIDERS, true) || in_array($p, self::FILE_PROVIDERS, true)) {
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
        return !in_array($p, self::UNVERIFIED_PROVIDERS, true);
    }

    /**
     * Cabinets / docs where staff obtain tokens and OAuth apps.
     * @return list<array{url:string,label_key:string}>
     */
    public static function portalLinks(string $provider): array
    {
        $p = self::normalizeProvider($provider);
        $map = [
            'tochka' => [
                ['url' => 'https://id.tochka.com/cabinet/oauth-apps/new', 'label_key' => 'banks.portal.tochka_oauth_new'],
                ['url' => 'https://id.tochka.com/cabinet/oauth-apps', 'label_key' => 'banks.portal.tochka_oauth_list'],
                ['url' => 'https://developers.tochka.com/docs/tochka-api/', 'label_key' => 'banks.portal.tochka_docs'],
            ],
            'alfa_ul' => [
                ['url' => 'https://developers.alfabank.ru/', 'label_key' => 'banks.portal.alfa_dev'],
                ['url' => 'https://alfabank.ru/sme/alfaapi/', 'label_key' => 'banks.portal.alfa_api'],
            ],
            'tbank_ul' => [
                ['url' => 'https://business.tbank.ru/', 'label_key' => 'banks.portal.tbank_cabinet'],
                ['url' => 'https://developer.tinkoff.ru/docs/intro/manuals/self-service-auth', 'label_key' => 'banks.portal.tbank_token'],
                ['url' => 'https://developer.tinkoff.ru/tapi/', 'label_key' => 'banks.portal.tbank_docs'],
            ],
            'tbank_fl' => [
                ['url' => 'https://developer.tinkoff.ru/docs/intro/partner/tid', 'label_key' => 'banks.portal.tbank_tid'],
                ['url' => 'https://developer.tinkoff.ru/tapi/', 'label_key' => 'banks.portal.tbank_docs'],
            ],
            'sber_ul' => [
                ['url' => 'https://developers.sber.ru/portal/products/sber-api', 'label_key' => 'banks.portal.sber_api'],
                ['url' => 'https://developers.sber.ru/docs/ru/sber-api/start/oauth', 'label_key' => 'banks.portal.sber_oauth'],
            ],
            'sber_fl' => [
                ['url' => 'https://developers.sber.ru/docs/ru/sberid/service/overview', 'label_key' => 'banks.portal.sber_id'],
                ['url' => 'https://developers.sber.ru/portal/products/sber-api', 'label_key' => 'banks.portal.sber_api'],
            ],
        ];
        return $map[$p] ?? [];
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
        return [
            'default_move_type_id',
            'file_skip_purpose_regex',
            'classify_rules_json',
            'auto_sync_enabled',
            'auto_sync_lookback_days',
            'worker_token',
            'tochka_sandbox',
            'tochka_client_id',
            'tochka_client_secret',
            'tochka_redirect_uri',
            'alfa_ul_sandbox',
            'alfa_ul_client_id',
            'alfa_ul_client_secret',
            'alfa_ul_api_key',
            'alfa_ul_redirect_uri',
            'alfa_ul_scope',
            // mTLS file paths are set only via BanksCertStorage upload (not blanked from form).
            'alfa_ul_mtls_pass',
            'alfa_fl_sandbox',
            'alfa_fl_client_id',
            'alfa_fl_client_secret',
            'alfa_fl_redirect_uri',
            'alfa_fl_scope',
            'tbank_ul_access_token',
            'tbank_ul_client_id',
            'tbank_ul_client_secret',
            'tbank_ul_redirect_uri',
            'tbank_fl_client_id',
            'tbank_fl_client_secret',
            'tbank_fl_redirect_uri',
            'sber_ul_client_id',
            'sber_ul_client_secret',
            'sber_ul_redirect_uri',
            'sber_fl_client_id',
            'sber_fl_client_secret',
            'sber_fl_redirect_uri',
            'sber_fl_auth_base',
            'sber_fl_token_url',
            'sber_fl_api_base',
        ];
    }

    /** @return list<string> secret keys — empty post keeps previous */
    public static function secretKeys(): array
    {
        return [
            'worker_token',
            'tochka_client_secret',
            'alfa_ul_client_secret',
            'alfa_ul_api_key',
            'alfa_ul_mtls_pass',
            'alfa_fl_client_secret',
            'tbank_ul_access_token',
            'tbank_ul_client_secret',
            'tbank_fl_client_secret',
            'sber_ul_client_secret',
            'sber_fl_client_secret',
        ];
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
            if ($key === 'tochka_sandbox' || $key === 'alfa_ul_sandbox' || $key === 'alfa_fl_sandbox') {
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
        foreach (['alfa_ul_mtls_cert', 'alfa_ul_mtls_key', 'alfa_ul_mtls_ca'] as $mk) {
            $out[$mk] = (string)self::get($mk, '');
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
    /**
     * Copy partner app client_id/secret from Alfa UL into alfa_fl (same selfservice app).
     * Does not change UL scopes; sets FL scope to PP defaults if empty.
     */
    public static function reuseAlfaUlAppForFl(): void
    {
        $clientId = trim((string)self::get('alfa_ul_client_id', ''));
        $secret = trim((string)self::get('alfa_ul_client_secret', ''));
        if ($clientId === '' || $secret === '') {
            // Fall back to prod integration row
            if (class_exists('BanksIntegrationRepository', false) && BanksIntegrationRepository::ready()) {
                $prod = BanksIntegrationRepository::findByProviderEnv('alfa_ul', 'prod', true);
                if ($prod) {
                    if ($clientId === '') {
                        $clientId = trim((string)($prod['client_id'] ?? ''));
                    }
                    if ($secret === '') {
                        $secret = trim((string)($prod['client_secret'] ?? ''));
                    }
                }
            }
        }
        if ($clientId === '') {
            throw new RuntimeException('alfa_ul client_id empty — cannot reuse for alfa_fl');
        }
        Config::set('banks', 'alfa_fl_client_id', $clientId);
        if ($secret !== '') {
            Config::set('banks', 'alfa_fl_client_secret', $secret);
        }
        $scope = trim((string)self::get('alfa_fl_scope', ''));
        if ($scope === '' || $scope === 'openid obru_accounts_pe') {
            Config::set('banks', 'alfa_fl_scope', 'openid accounts operations-history');
        }
        $redir = trim((string)self::get('alfa_fl_redirect_uri', ''));
        if ($redir === '') {
            Config::set('banks', 'alfa_fl_redirect_uri', self::oauthRedirectUri('alfa_fl'));
        }
    }

    public static function saveFromPost(array $post, bool $partial = false, ?string $tab = null): void
    {
        if (!empty($post['alfa_fl_reuse_ul_app']) || !empty($post['reuse_ul_app'])) {
            self::reuseAlfaUlAppForFl();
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
                    Config::set('banks', $key, $incoming);
                }
                continue;
            }
            if ($key === 'tochka_sandbox' || $key === 'alfa_ul_sandbox' || $key === 'alfa_fl_sandbox' || $key === 'auto_sync_enabled') {
                Config::set('banks', $key, !empty($post[$key]) ? '1' : '0');
                continue;
            }
            if ($key === 'default_move_type_id') {
                Config::set('banks', $key, (string)max(0, (int)($post[$key] ?? 0)));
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
                Config::set('banks', $key, $raw);
                continue;
            }
            if ($key === 'classify_rules_json') {
                $raw = trim((string)($post[$key] ?? ''));
                if ($raw === '') {
                    Config::set('banks', $key, '');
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
                Config::set('banks', $key, json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                continue;
            }
            if ($key === 'auto_sync_lookback_days') {
                Config::set('banks', $key, (string)max(1, min(90, (int)($post[$key] ?? 2))));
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
            Config::set('banks', $key, $val);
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
