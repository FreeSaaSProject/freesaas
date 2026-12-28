<?php
declare(strict_types=1);

/** T-Bank UL: creds, settings/wizard HTML, self-service token connect. */
final class BanksTbankUlHub
{
    public const PROVIDER = 'tbank_ul';

    /** @return array<string,mixed> */
    public static function registerMeta(): array
    {
        return [
            'module' => 'banks_tbank_ul',
            'label_key' => 'banks_tbank_ul.module.name',
            'kind' => 'oauth',
            'unverified' => true,
            'client_class' => 'TbankUlClient',
            'settings_keys' => [
                'tbank_ul_access_token',
                'tbank_ul_client_id',
                'tbank_ul_client_secret',
                'tbank_ul_redirect_uri',
            ],
            'secret_keys' => ['tbank_ul_access_token', 'tbank_ul_client_secret'],
            'portal_links' => [
                ['url' => 'https://business.tbank.ru/', 'label_key' => 'banks_tbank_ul.portal.cabinet'],
                ['url' => 'https://developer.tinkoff.ru/docs/intro/manuals/self-service-auth', 'label_key' => 'banks_tbank_ul.portal.token'],
                ['url' => 'https://developer.tinkoff.ru/tapi/', 'label_key' => 'banks_tbank_ul.portal.docs'],
            ],
            'creds' => [self::class, 'creds'],
            'configured' => [self::class, 'configured'],
        ];
    }

    /** @return array{client_id:string,client_secret:string,redirect_uri:string,scope:string,auth_base:string,token_url:string,api_base:string,sandbox:bool} */
    public static function creds(): array
    {
        return [
            'client_id' => trim((string)BanksConfig::get('tbank_ul_client_id', '')),
            'client_secret' => trim((string)BanksConfig::get('tbank_ul_client_secret', '')),
            'redirect_uri' => trim((string)BanksConfig::get('tbank_ul_redirect_uri', '')),
            'scope' => trim((string)BanksConfig::get(
                'tbank_ul_scope',
                'opensme/inn/0/kpp/0/bank-accounts/get opensme/inn/0/kpp/0/bank-statements/get'
            )),
            'auth_base' => rtrim(trim((string)BanksConfig::get('tbank_ul_auth_base', 'https://id.tbank.ru')), '/'),
            'token_url' => trim((string)BanksConfig::get('tbank_ul_token_url', 'https://id.tbank.ru/auth/token')),
            'api_base' => rtrim(trim((string)BanksConfig::get('tbank_ul_api_base', 'https://business.tbank.ru/openapi')), '/'),
            'sandbox' => false,
        ];
    }

    public static function configured(): bool
    {
        if (trim((string)BanksConfig::get('tbank_ul_access_token', '')) !== '') {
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
        $payload['html'] = View::capture('settings_form', ['cfg' => $cfg], 'banks_tbank_ul');
        $payload['handled'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onSetupPanel($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        if ((string)($payload['panel'] ?? '') !== 'tbank_creds') {
            return $payload;
        }
        $cfg = is_array($payload['cfg'] ?? null) ? $payload['cfg'] : [];
        $payload['html'] = View::capture('setup_creds', [
            'cfg' => $cfg,
            'stepId' => (string)($payload['step_id'] ?? 'creds'),
        ], 'banks_tbank_ul');
        $payload['handled'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onOauthStart($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $static = trim((string)BanksConfig::get('tbank_ul_access_token', ''));
        if ($static === '') {
            return $payload;
        }
        $id = BankConnectionsRepository::create([
            'provider' => self::PROVIDER,
            'status' => 'active',
            'access_token' => $static,
            'refresh_token' => '',
            'expires_at' => time() + 86400 * 90,
            'consent_id' => 'self_service',
            'label' => BanksConfig::providerLabel(self::PROVIDER) . ' token',
            'user_id' => Auth::userId(),
        ]);
        $payload['handled'] = true;
        $payload['result'] = [
            'url' => '/banks/connections/' . $id,
            'consent_id' => 'self_service',
            'state' => (string)($payload['state'] ?? ''),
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
        $static = trim((string)BanksConfig::get('tbank_ul_access_token', ''));
        if ($static === '') {
            return $payload;
        }
        $payload['handled'] = true;
        $payload['access_token'] = $static;
        return $payload;
    }
}
