<?php
declare(strict_types=1);

/** Tochka plugin: creds, settings/wizard HTML, sandbox connect. */
final class BanksTochkaHub
{
    public const PROVIDER = 'tochka';

    /** @return array<string,mixed> */
    public static function registerMeta(): array
    {
        return [
            'module' => 'banks_tochka',
            'label_key' => 'banks_tochka.module.name',
            'kind' => 'oauth',
            'unverified' => false,
            'client_class' => 'TochkaClient',
            'settings_keys' => [
                'tochka_sandbox',
                'tochka_client_id',
                'tochka_client_secret',
                'tochka_redirect_uri',
            ],
            'secret_keys' => ['tochka_client_secret'],
            'checkbox_keys' => ['tochka_sandbox'],
            'portal_links' => [
                ['url' => 'https://id.tochka.com/cabinet/oauth-apps/new', 'label_key' => 'banks_tochka.portal.oauth_new'],
                ['url' => 'https://id.tochka.com/cabinet/oauth-apps', 'label_key' => 'banks_tochka.portal.oauth_list'],
                ['url' => 'https://developers.tochka.com/docs/tochka-api/', 'label_key' => 'banks_tochka.portal.docs'],
            ],
            'creds' => [self::class, 'creds'],
            'configured' => [self::class, 'configured'],
        ];
    }

    /** @return array{client_id:string,client_secret:string,redirect_uri:string,scope:string,auth_base:string,token_url:string,api_base:string,sandbox:bool} */
    public static function creds(): array
    {
        $auth = rtrim(trim((string)BanksConfig::get('tochka_auth_base', 'https://enter.tochka.com')), '/');
        return [
            'client_id' => trim((string)BanksConfig::get('tochka_client_id', '')),
            'client_secret' => trim((string)BanksConfig::get('tochka_client_secret', '')),
            'redirect_uri' => trim((string)BanksConfig::get('tochka_redirect_uri', '')),
            'scope' => trim((string)BanksConfig::get('tochka_scope', 'accounts balances customers statements')),
            'auth_base' => $auth,
            'token_url' => $auth . '/connect/token',
            'api_base' => rtrim(trim((string)BanksConfig::get('tochka_api_base', 'https://enter.tochka.com/uapi')), '/'),
            'sandbox' => (int)BanksConfig::get('tochka_sandbox', 0) === 1,
        ];
    }

    public static function configured(): bool
    {
        if ((int)BanksConfig::get('tochka_sandbox', 0) === 1) {
            return true;
        }
        $c = self::creds();
        return $c['client_id'] !== '' && $c['client_secret'] !== '';
    }

    /** @param mixed $payload @return mixed */
    public static function onSettingsForm($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $cfg = is_array($payload['cfg'] ?? null) ? $payload['cfg'] : [];
        $payload['html'] = View::capture('settings_form', ['cfg' => $cfg], 'banks_tochka');
        $payload['handled'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onSetupPanel($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        if ((string)($payload['panel'] ?? '') !== 'tochka_creds') {
            return $payload;
        }
        $cfg = is_array($payload['cfg'] ?? null) ? $payload['cfg'] : [];
        $payload['html'] = View::capture('setup_creds', [
            'cfg' => $cfg,
            'stepId' => (string)($payload['step_id'] ?? 'sandbox_or_oauth'),
        ], 'banks_tochka');
        $payload['handled'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onOauthStart($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        if (empty(self::creds()['sandbox'])) {
            return $payload;
        }
        $state = (string)($payload['state'] ?? '');
        $id = BankConnectionsRepository::create([
            'provider' => self::PROVIDER,
            'status' => 'active',
            'access_token' => 'sandbox.jwt.token',
            'refresh_token' => '',
            'expires_at' => time() + 86400 * 365,
            'consent_id' => 'sandbox',
            'label' => BanksConfig::providerLabel(self::PROVIDER) . ' sandbox',
            'user_id' => Auth::userId(),
        ]);
        $payload['handled'] = true;
        $payload['result'] = [
            'url' => '/banks/connections/' . $id,
            'consent_id' => 'sandbox',
            'state' => $state,
            'provider' => self::PROVIDER,
            'sandbox_connection_id' => $id,
        ];
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onAccessToken($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        if (empty(self::creds()['sandbox'])) {
            return $payload;
        }
        $payload['handled'] = true;
        $payload['access_token'] = 'sandbox.jwt.token';
        return $payload;
    }
}
