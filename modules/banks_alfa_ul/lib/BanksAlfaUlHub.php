<?php
declare(strict_types=1);

/** Alfa UL: creds, wizard, settings, integrations, CSR/probe, OAuth shortcuts. */
final class BanksAlfaUlHub
{
    public const PROVIDER = 'alfa_ul';

    /** @return array<string,mixed> */
    public static function registerMeta(): array
    {
        return [
            'module' => 'banks_alfa_ul',
            'label_key' => 'banks_alfa_ul.module.name',
            'kind' => 'oauth',
            'unverified' => false,
            'client_class' => 'AlfaUlClient',
            'settings_keys' => [
                'alfa_ul_sandbox',
                'alfa_ul_client_id',
                'alfa_ul_client_secret',
                'alfa_ul_api_key',
                'alfa_ul_redirect_uri',
                'alfa_ul_scope',
                'alfa_ul_mtls_pass',
            ],
            'secret_keys' => [
                'alfa_ul_client_secret',
                'alfa_ul_api_key',
                'alfa_ul_mtls_pass',
            ],
            'checkbox_keys' => ['alfa_ul_sandbox'],
            'portal_links' => [
                ['url' => 'https://developers.alfabank.ru/', 'label_key' => 'banks_alfa_ul.portal.dev'],
                ['url' => 'https://alfabank.ru/sme/alfaapi/', 'label_key' => 'banks_alfa_ul.portal.api'],
            ],
            'creds' => [self::class, 'creds'],
            'configured' => [self::class, 'configured'],
        ];
    }

    /** @return array{client_id:string,client_secret:string,redirect_uri:string,scope:string,auth_base:string,token_url:string,api_base:string,sandbox:bool} */
    public static function creds(): array
    {
        $sandbox = (int)BanksConfig::get('alfa_ul_sandbox', 0) === 1;
        if ($sandbox) {
            $authBase = 'https://id-sandbox.alfabank.ru';
            $tokenUrl = 'https://sandbox.alfabank.ru/oidc/token';
            $apiBase = 'https://sandbox.alfabank.ru';
        } else {
            $authBase = rtrim(trim((string)BanksConfig::get('alfa_ul_auth_base', 'https://id.alfabank.ru')), '/')
                ?: 'https://id.alfabank.ru';
            $tokenUrl = trim((string)BanksConfig::get('alfa_ul_token_url', 'https://baas.alfabank.ru/oidc/token'))
                ?: 'https://baas.alfabank.ru/oidc/token';
            $apiBase = rtrim(trim((string)BanksConfig::get('alfa_ul_api_base', 'https://baas.alfabank.ru')), '/')
                ?: 'https://baas.alfabank.ru';
        }
        return [
            'client_id' => trim((string)BanksConfig::get('alfa_ul_client_id', '')),
            'client_secret' => trim((string)BanksConfig::get('alfa_ul_client_secret', '')),
            'redirect_uri' => trim((string)BanksConfig::get('alfa_ul_redirect_uri', '')),
            'scope' => trim((string)BanksConfig::get('alfa_ul_scope', 'openid customer transactions profile email')),
            'auth_base' => $authBase,
            'token_url' => $tokenUrl,
            'api_base' => $apiBase,
            'sandbox' => $sandbox,
        ];
    }

    public static function configured(): bool
    {
        if (trim((string)BanksConfig::get('alfa_ul_api_key', '')) !== '') {
            return true;
        }
        $c = self::creds();
        if ($c['client_id'] !== '' && $c['client_secret'] !== '') {
            return true;
        }
        if (!BanksIntegrationRepository::ready()) {
            return false;
        }
        foreach (BanksIntegrationRepository::listByProvider(self::PROVIDER) as $ai) {
            $full = BanksIntegrationRepository::find((int)$ai['id'], true);
            if ($full && BanksIntegrationRepository::isConfigured($full)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function onSetupSteps($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        if (!empty($payload['steps']) && is_array($payload['steps'])) {
            return $payload;
        }
        $sandbox = 'https://developers.alfabank.ru/selfservice/sandbox/accounts';
        $prod = 'https://developers.alfabank.ru/selfservice/prod/accounts';
        $payload['steps'] = [
            BanksSetupWizard::step('intro', 'banks_alfa_ul.setup.intro', 'banks_alfa_ul.setup.intro_hint', [
                ['label' => t('banks_alfa_ul.setup.link_sandbox'), 'href' => $sandbox],
                ['label' => t('banks_alfa_ul.setup.link_prod'), 'href' => $prod],
            ], false, 'intro', ['mark_done'], 'banks_alfa_ul.setup.ask.intro', [$sandbox, $prod]),
            BanksSetupWizard::step('egress', 'banks.setup.step.egress', 'banks.setup.step.egress_hint', [], true, 'egress',
                ['read_egress'], 'banks.setup.agent.ask.egress', []),
            BanksSetupWizard::step('sandbox_tls', 'banks_alfa_ul.setup.sandbox_tls', 'banks_alfa_ul.setup.sandbox_tls_hint', [], true, 'sandbox_tls',
                ['upload_cert', 'upload_key'], 'banks_alfa_ul.setup.ask.tls', []),
            BanksSetupWizard::step('sandbox_creds', 'banks_alfa_ul.setup.sandbox_creds', 'banks_alfa_ul.setup.sandbox_creds_hint', [
                ['label' => t('banks_alfa_ul.setup.link_sandbox'), 'href' => $sandbox],
            ], true, 'sandbox_creds',
                ['save_settings', 'probe'], 'banks_alfa_ul.setup.ask.sandbox_creds', [$sandbox]),
            BanksSetupWizard::step('connect_sandbox', 'banks_alfa_ul.setup.connect_sandbox', 'banks_alfa_ul.setup.connect_sandbox_hint', [], true, 'connect',
                ['oauth_start'], 'banks.setup.agent.ask.connect', []),
            BanksSetupWizard::step('prod_integration', 'banks_alfa_ul.setup.prod_integration', 'banks_alfa_ul.setup.prod_integration_hint', [
                ['label' => t('banks_alfa_ul.setup.link_prod_h2h'), 'href' => $prod],
            ], false, 'prod_integration',
                ['read_redirect_uri', 'mark_done'], 'banks_alfa_ul.setup.ask.prod_integration', [$prod]),
            BanksSetupWizard::step('prod_csr', 'banks_alfa_ul.setup.prod_csr', 'banks_alfa_ul.setup.prod_csr_hint', [
                ['label' => t('banks_alfa_ul.csr.tls_docs'), 'href' => 'https://developers.alfabank.ru/products/alfa-api/documentation/articles/selfservice/articles/tls/tls'],
            ], false, 'prod_csr',
                ['csr_generate'], 'banks_alfa_ul.setup.ask.csr', [$prod]),
            BanksSetupWizard::step('prod_cert', 'banks_alfa_ul.setup.prod_cert', 'banks_alfa_ul.setup.prod_cert_hint', [], false, 'prod_cert',
                ['upload_cert', 'save_settings'], 'banks_alfa_ul.setup.ask.prod_cert', [$prod]),
            BanksSetupWizard::step('connect_prod', 'banks_alfa_ul.setup.connect_prod', 'banks_alfa_ul.setup.connect_prod_hint', [], false, 'connect',
                ['oauth_start'], 'banks.setup.agent.ask.connect', []),
        ];
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function onSetupAutoComplete($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $stepId = (string)($payload['step_id'] ?? '');
        $mtls = is_array($payload['mtls'] ?? null) ? $payload['mtls'] : [];
        if ($stepId === 'prod_csr' && class_exists('BanksAlfaCsr', false)) {
            $csr = BanksAlfaCsr::csrStatus();
            $payload['complete'] = !empty($csr['readable']);
            return $payload;
        }
        if ($stepId === 'prod_cert') {
            $payload['complete'] = !empty($mtls['cert']['readable'])
                && (int)BanksConfig::get('alfa_ul_sandbox', 0) !== 1
                && self::configured();
            return $payload;
        }
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function onHubPanels($payload)
    {
        if (!is_array($payload) || !BanksIntegrationRepository::ready()) {
            return $payload;
        }
        self::ensureSlots();
        $cards = [];
        foreach (BanksIntegrationRepository::listByProvider(self::PROVIDER) as $ai) {
            $aid = (int)($ai['id'] ?? 0);
            if ($aid < 1) {
                continue;
            }
            $cards[] = [
                'label' => (string)($ai['label'] ?? ''),
                'env' => (string)($ai['env'] ?? ''),
                'status' => (string)($ai['status'] ?? ''),
                'settings_href' => '/banks/integrations/' . $aid,
                'connect_href' => '/banks/oauth/alfa_ul/start?integration_id=' . $aid,
            ];
        }
        if ($cards === []) {
            return $payload;
        }
        $panels = is_array($payload['panels'] ?? null) ? $payload['panels'] : [];
        $panels[] = [
            'id' => 'alfa_ul_integrations',
            'title' => t('banks_alfa_ul.int.heading'),
            'lede' => t('banks_alfa_ul.int.lede'),
            'cards' => $cards,
        ];
        $payload['panels'] = $panels;
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function onProviderConfigured($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        if (!empty($payload['configured'])) {
            return $payload;
        }
        if (self::configured()) {
            $payload['configured'] = true;
        }
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onSettingsForm($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $cfg = is_array($payload['cfg'] ?? null) ? $payload['cfg'] : [];
        $payload['html'] = View::capture('settings_form', [
            'cfg' => $cfg,
            'mtls' => BanksCertStorage::statusForProvider(self::PROVIDER),
            'csr' => BanksAlfaCsr::csrStatus(),
            'egress' => BanksEgressIp::detect(),
        ], 'banks_alfa_ul');
        $payload['handled'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onSetupPanel($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $panel = (string)($payload['panel'] ?? '');
        $map = [
            'sandbox_tls' => 'setup_tls',
            'prod_cert' => 'setup_tls',
            'sandbox_creds' => 'setup_sandbox_creds',
            'prod_csr' => 'setup_csr',
            'prod_integration' => 'setup_prod_integration',
        ];
        if (!isset($map[$panel])) {
            return $payload;
        }
        $cfg = is_array($payload['cfg'] ?? null) ? $payload['cfg'] : [];
        $payload['html'] = View::capture($map[$panel], [
            'cfg' => $cfg,
            'panel' => $panel,
            'stepId' => (string)($payload['step_id'] ?? $panel),
            'mtls' => is_array($payload['mtls'] ?? null)
                ? $payload['mtls']
                : BanksCertStorage::statusForProvider(self::PROVIDER),
            'csr' => is_array($payload['csr'] ?? null) ? $payload['csr'] : BanksAlfaCsr::csrStatus(),
            'egress' => is_array($payload['egress'] ?? null) ? $payload['egress'] : BanksEgressIp::detect(),
        ], 'banks_alfa_ul');
        $payload['handled'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onIntegrationsEnsure($payload)
    {
        self::ensureSlots();
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onIntegrationCreds($payload)
    {
        if (!is_array($payload) || !is_array($payload['integration'] ?? null)) {
            return $payload;
        }
        $int = $payload['integration'];
        if ((string)($int['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $creds = is_array($payload['creds'] ?? null) ? $payload['creds'] : [];
        $sandbox = BanksIntegrationRepository::isSandbox($int);
        if ($sandbox) {
            $creds['auth_base'] = 'https://id-sandbox.alfabank.ru';
            $creds['token_url'] = 'https://sandbox.alfabank.ru/oidc/token';
            $creds['api_base'] = 'https://sandbox.alfabank.ru';
        } else {
            $creds['auth_base'] = 'https://id.alfabank.ru';
            $creds['token_url'] = 'https://baas.alfabank.ru/oidc/token';
            $creds['api_base'] = 'https://baas.alfabank.ru';
        }
        $creds['sandbox'] = $sandbox;
        if (trim((string)($creds['scope'] ?? '')) === '') {
            $creds['scope'] = 'openid customer transactions profile email';
        }
        $payload['creds'] = $creds;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onOauthStart($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $integrationId = (int)($payload['integration_id'] ?? 0);
        $state = (string)($payload['state'] ?? '');
        if ($integrationId > 0) {
            $payload['handled'] = true;
            $payload['result'] = self::startIntegration($integrationId, $state);
            return $payload;
        }
        self::ensureSlots();
        $prod = BanksIntegrationRepository::findByProviderEnv(self::PROVIDER, 'prod', true);
        $sand = BanksIntegrationRepository::findByProviderEnv(self::PROVIDER, 'sandbox', true);
        $pick = null;
        if ($prod && BanksIntegrationRepository::isConfigured($prod)) {
            $pick = $prod;
        } elseif ($sand && BanksIntegrationRepository::isConfigured($sand)) {
            $pick = $sand;
        }
        if ($pick) {
            $payload['handled'] = true;
            $payload['result'] = self::startIntegration((int)$pick['id'], $state);
            return $payload;
        }
        AlfaUlClient::useIntegration(0);
        $apiKey = AlfaUlClient::apiKey();
        if ($apiKey === '') {
            return $payload;
        }
        $sandbox = !empty(self::creds()['sandbox']);
        $id = BankConnectionsRepository::create([
            'provider' => self::PROVIDER,
            'status' => 'active',
            'access_token' => $apiKey,
            'refresh_token' => '',
            'expires_at' => time() + 86400 * 365,
            'consent_id' => $sandbox ? 'api_key_sandbox' : 'api_key',
            'label' => BanksConfig::providerLabel(self::PROVIDER)
                . ($sandbox ? ' ApiKey sandbox' : ' ApiKey'),
            'user_id' => Auth::userId(),
            'meta' => ['auth' => 'api_key', 'sandbox' => $sandbox ? 1 : 0],
        ]);
        $payload['handled'] = true;
        $payload['result'] = [
            'url' => '/banks/connections/' . $id,
            'consent_id' => 'api_key',
            'state' => $state,
            'provider' => self::PROVIDER,
            'sandbox_connection_id' => $id,
        ];
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onBeforeExchange($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $iid = (int)($payload['integration_id'] ?? 0);
        if ($iid > 0) {
            AlfaUlClient::useIntegration($iid);
        }
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onAfterConnect($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $iid = (int)($payload['integration_id'] ?? 0);
        $cid = (int)($payload['connection_id'] ?? 0);
        if ($iid > 0 && $cid > 0 && !empty($payload['sandbox'])) {
            self::runScopeProbe($cid, $iid);
        }
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onAccessToken($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $access = (string)($payload['access_token'] ?? '');
        if (AlfaUlClient::isApiKeyToken($access)) {
            $payload['handled'] = true;
            $payload['access_token'] = $access;
        }
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onScopeProbe($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $cid = (int)($payload['connection_id'] ?? 0);
        $iid = (int)($payload['integration_id'] ?? 0);
        $payload['results'] = self::runScopeProbe($cid, $iid);
        $payload['handled'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onProbe($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $provider = (string)($payload['provider'] ?? '');
        if ($provider !== '' && $provider !== self::PROVIDER) {
            return $payload;
        }
        if ($provider === '') {
            $payload['provider'] = self::PROVIDER;
        }
        $payload['handled'] = true;
        $payload['result'] = AlfaUlClient::probeCredentials();
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onCsrStatus($payload)
    {
        if (!is_array($payload) || !self::ownsCsrProvider($payload)) {
            return $payload;
        }
        $payload['handled'] = true;
        $payload['csr'] = BanksAlfaCsr::csrStatus();
        $payload['provider'] = self::PROVIDER;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onCsrGenerate($payload)
    {
        if (!is_array($payload) || !self::ownsCsrProvider($payload)) {
            return $payload;
        }
        $in = is_array($payload['input'] ?? null) ? $payload['input'] : [];
        if (trim((string)($in['client_id'] ?? '')) === '') {
            $in['client_id'] = trim((string)BanksConfig::get('alfa_ul_client_id', ''));
        }
        $payload['handled'] = true;
        $payload['generated'] = BanksAlfaCsr::generate($in);
        $payload['csr'] = BanksAlfaCsr::csrStatus();
        $payload['provider'] = self::PROVIDER;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onCsrDownload($payload)
    {
        if (!is_array($payload) || !self::ownsCsrProvider($payload)) {
            return $payload;
        }
        $st = BanksAlfaCsr::csrStatus();
        $payload['handled'] = true;
        $payload['status'] = $st;
        $name = BanksAlfaCsr::downloadFilename(
            (string)(Config::get('app', 'name', '') ?: 'Company')
        );
        if (preg_match('/O=([^,]+)/', (string)($st['subject'] ?? ''), $m)) {
            $name = BanksAlfaCsr::downloadFilename(trim($m[1]));
        }
        $payload['filename'] = $name;
        $payload['path'] = (string)($st['path'] ?? '');
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onStatusExtra($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $warnings = is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [];
        if ((int)BanksConfig::get('alfa_ul_sandbox', 0) === 1) {
            $mtls = BanksCertStorage::statusForProvider(self::PROVIDER);
            if (empty($mtls['cert']['readable']) || empty($mtls['key']['readable'])) {
                $warnings[] = [
                    'code' => 'alfa_ul_mtls_from_email',
                    'message' => 'Sandbox mTLS: upload cert+key from Alfa email test_cert.zip (not cabinet API Key). Then POST /agent/banks/probe',
                ];
            }
        }
        $payload['warnings'] = $warnings;
        self::ensureSlots();
        $payload['integrations'] = BanksIntegrationRepository::listByProvider(self::PROVIDER);
        $mtlsAll = is_array($payload['mtls'] ?? null) ? $payload['mtls'] : [];
        $mtlsAll[self::PROVIDER] = BanksCertStorage::statusForProvider(self::PROVIDER);
        $payload['mtls'] = $mtlsAll;
        $csrAll = is_array($payload['csr'] ?? null) ? $payload['csr'] : [];
        $csrAll[self::PROVIDER] = BanksAlfaCsr::csrStatus();
        $payload['csr'] = $csrAll;
        $payload['redirect_uri_' . self::PROVIDER] = BanksConfig::oauthRedirectUri(self::PROVIDER);
        return $payload;
    }

    public static function ensureSlots(): void
    {
        if (!BanksIntegrationRepository::ready()) {
            return;
        }
        self::migrateFromIniIfNeeded();
        foreach ([BanksIntegrationRepository::ENV_SANDBOX, BanksIntegrationRepository::ENV_PROD] as $env) {
            if (BanksIntegrationRepository::findByProviderEnv(self::PROVIDER, $env) === null) {
                BanksIntegrationRepository::create([
                    'provider' => self::PROVIDER,
                    'env' => $env,
                    'label' => BanksConfig::providerLabel(self::PROVIDER) . ' ' . $env,
                    'status' => 'draft',
                    'scope' => 'openid customer transactions profile email',
                    'redirect_uri' => BanksConfig::oauthRedirectUri(self::PROVIDER),
                ]);
            }
        }
    }

    /** @return array{created:list<int>,skipped:bool} */
    public static function migrateFromIniIfNeeded(): array
    {
        if (!BanksIntegrationRepository::ready()) {
            return ['created' => [], 'skipped' => true];
        }
        $existing = BanksIntegrationRepository::listByProvider(self::PROVIDER);
        if ($existing !== []) {
            return ['created' => [], 'skipped' => true];
        }
        $clientId = trim((string)BanksConfig::get('alfa_ul_client_id', ''));
        $secret = trim((string)BanksConfig::get('alfa_ul_client_secret', ''));
        $apiKey = trim((string)BanksConfig::get('alfa_ul_api_key', ''));
        $scope = trim((string)BanksConfig::get('alfa_ul_scope', 'openid customer transactions profile email'));
        $redirect = trim((string)BanksConfig::get('alfa_ul_redirect_uri', ''));
        if ($redirect === '') {
            $redirect = BanksConfig::oauthRedirectUri(self::PROVIDER);
        }
        $sandboxFlag = (int)BanksConfig::get('alfa_ul_sandbox', 0) === 1;
        if ($clientId === '' && $apiKey === '') {
            $created = [];
            foreach ([BanksIntegrationRepository::ENV_SANDBOX, BanksIntegrationRepository::ENV_PROD] as $env) {
                $created[] = BanksIntegrationRepository::create([
                    'provider' => self::PROVIDER,
                    'env' => $env,
                    'label' => BanksConfig::providerLabel(self::PROVIDER) . ' ' . $env,
                    'status' => 'draft',
                    'scope' => $scope,
                    'redirect_uri' => $redirect,
                ]);
            }
            return ['created' => $created, 'skipped' => false];
        }
        $env = $sandboxFlag ? BanksIntegrationRepository::ENV_SANDBOX : BanksIntegrationRepository::ENV_PROD;
        $id = BanksIntegrationRepository::create([
            'provider' => self::PROVIDER,
            'env' => $env,
            'label' => BanksConfig::providerLabel(self::PROVIDER) . ' ' . $env . ' (from ini)',
            'status' => 'active',
            'client_id' => $clientId,
            'client_secret' => $secret !== '' ? $secret : null,
            'api_key' => $apiKey !== '' ? $apiKey : null,
            'scope' => $scope,
            'redirect_uri' => $redirect,
            'mtls_cert' => trim((string)BanksConfig::get('alfa_ul_mtls_cert', '')),
            'mtls_key' => trim((string)BanksConfig::get('alfa_ul_mtls_key', '')),
            'mtls_ca' => trim((string)BanksConfig::get('alfa_ul_mtls_ca', '')),
            'mtls_pass' => trim((string)BanksConfig::get('alfa_ul_mtls_pass', '')),
        ]);
        $other = $env === BanksIntegrationRepository::ENV_SANDBOX
            ? BanksIntegrationRepository::ENV_PROD
            : BanksIntegrationRepository::ENV_SANDBOX;
        $otherId = BanksIntegrationRepository::create([
            'provider' => self::PROVIDER,
            'env' => $other,
            'label' => BanksConfig::providerLabel(self::PROVIDER) . ' ' . $other,
            'status' => 'draft',
            'scope' => $scope,
            'redirect_uri' => $redirect,
        ]);
        return ['created' => [$id, $otherId], 'skipped' => false];
    }

    /**
     * @return array{url:string,consent_id:string,state:string,provider:string,sandbox_connection_id?:int,integration_id:int}
     */
    private static function startIntegration(int $integrationId, string $state): array
    {
        $int = BanksIntegrationRepository::find($integrationId, true);
        if (!$int || (string)($int['provider'] ?? '') !== self::PROVIDER) {
            throw new RuntimeException(t('banks.err.not_configured'));
        }
        if (!BanksIntegrationRepository::isConfigured($int)) {
            throw new RuntimeException(t('banks.err.not_configured'));
        }
        AlfaUlClient::useIntegration($integrationId);
        $sandbox = BanksIntegrationRepository::isSandbox($int);
        BankOAuth::stampSession(['integration_id' => $integrationId, 'provider' => self::PROVIDER]);
        $apiKey = trim((string)($int['api_key'] ?? ''));
        if ($apiKey !== '') {
            $id = BankConnectionsRepository::create([
                'provider' => self::PROVIDER,
                'integration_id' => $integrationId,
                'status' => 'active',
                'access_token' => $apiKey,
                'refresh_token' => '',
                'expires_at' => time() + 86400 * 365,
                'consent_id' => $sandbox ? 'api_key_sandbox' : 'api_key',
                'label' => (string)($int['label'] ?? '') !== ''
                    ? (string)$int['label']
                    : (BanksConfig::providerLabel(self::PROVIDER) . ($sandbox ? ' ApiKey sandbox' : ' ApiKey')),
                'user_id' => Auth::userId(),
                'meta' => ['auth' => 'api_key', 'sandbox' => $sandbox ? 1 : 0, 'integration_id' => $integrationId],
            ]);
            if ($sandbox) {
                self::runScopeProbe($id, $integrationId);
            }
            return [
                'url' => '/banks/connections/' . $id,
                'consent_id' => 'api_key',
                'state' => $state,
                'provider' => self::PROVIDER,
                'sandbox_connection_id' => $id,
                'integration_id' => $integrationId,
            ];
        }
        $begun = AlfaUlClient::beginAuthorize($state);
        BankOAuth::stampSession(['consent_id' => $begun['consent_id'], 'integration_id' => $integrationId]);
        return [
            'url' => $begun['url'],
            'consent_id' => $begun['consent_id'],
            'state' => $state,
            'provider' => self::PROVIDER,
            'integration_id' => $integrationId,
        ];
    }

    /** @param array<string,mixed> $payload */
    private static function ownsCsrProvider(array $payload): bool
    {
        $provider = (string)($payload['provider'] ?? '');
        return $provider === '' || $provider === self::PROVIDER;
    }

    /**
     * @return list<array{scope:string,ok:bool,http:int,path:string,error:string}>
     */
    public static function runScopeProbe(int $connectionId, int $integrationId): array
    {
        AlfaUlClient::useIntegration($integrationId);
        $token = BankOAuth::accessToken($connectionId);
        $int = BanksIntegrationRepository::find($integrationId, true);
        $scopeStr = (string)($int['scope'] ?? '');
        $only = null;
        if ($scopeStr !== '') {
            $only = preg_split('/\s+/', $scopeStr) ?: [];
            $catalog = [];
            foreach (AlfaUlClient::scopeProbeCatalog() as $item) {
                $catalog[] = $item['scope'];
            }
            $only = array_values(array_unique(array_merge($catalog, $only)));
        }
        $results = AlfaUlClient::probeScopes($token, $only);
        $meta = is_array($int['meta'] ?? null) ? $int['meta'] : [];
        $meta['scope_probe'] = [
            'at' => time(),
            'connection_id' => $connectionId,
            'results' => $results,
        ];
        BanksIntegrationRepository::update($integrationId, [
            'meta' => $meta,
            'status' => 'active',
        ]);
        return $results;
    }
}
