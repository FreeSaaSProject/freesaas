<?php
declare(strict_types=1);

/** Sber FL Open Banking: extra base URLs on settings/wizard. */
final class BanksSberFlHub
{
    public const PROVIDER = 'sber_fl';

    /** @return array<string,mixed> */
    public static function registerMeta(): array
    {
        return [
            'module' => 'banks_sber_fl',
            'label_key' => 'banks_sber_fl.module.name',
            'kind' => 'oauth',
            'unverified' => true,
            'client_class' => 'SberFlClient',
            'settings_keys' => [
                'sber_fl_client_id',
                'sber_fl_client_secret',
                'sber_fl_redirect_uri',
                'sber_fl_auth_base',
                'sber_fl_token_url',
                'sber_fl_api_base',
            ],
            'secret_keys' => ['sber_fl_client_secret'],
            'portal_links' => [
                ['url' => 'https://developers.sber.ru/docs/ru/sberid/service/overview', 'label_key' => 'banks_sber_fl.portal.sber_id'],
                ['url' => 'https://developers.sber.ru/portal/products/sber-api', 'label_key' => 'banks_sber_fl.portal.sber_api'],
            ],
            'creds' => [self::class, 'creds'],
            'configured' => [self::class, 'configured'],
        ];
    }

    /** @return array{client_id:string,client_secret:string,redirect_uri:string,scope:string,auth_base:string,token_url:string,api_base:string,sandbox:bool} */
    public static function creds(): array
    {
        return [
            'client_id' => trim((string)BanksConfig::get('sber_fl_client_id', '')),
            'client_secret' => trim((string)BanksConfig::get('sber_fl_client_secret', '')),
            'redirect_uri' => trim((string)BanksConfig::get('sber_fl_redirect_uri', '')),
            'scope' => trim((string)BanksConfig::get('sber_fl_scope', 'openid obru_accounts_pe')),
            'auth_base' => rtrim(trim((string)BanksConfig::get('sber_fl_auth_base', '')), '/'),
            'token_url' => trim((string)BanksConfig::get('sber_fl_token_url', '')),
            'api_base' => rtrim(trim((string)BanksConfig::get('sber_fl_api_base', '')), '/'),
            'sandbox' => false,
        ];
    }

    public static function configured(): bool
    {
        $c = self::creds();
        return $c['client_id'] !== ''
            && $c['client_secret'] !== ''
            && $c['redirect_uri'] !== ''
            && $c['auth_base'] !== ''
            && $c['api_base'] !== ''
            && $c['token_url'] !== '';
    }

    /** @param mixed $payload @return mixed */
    public static function onSettingsForm($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        $cfg = is_array($payload['cfg'] ?? null) ? $payload['cfg'] : [];
        $payload['html'] = View::capture('settings_form', ['cfg' => $cfg], 'banks_sber_fl');
        $payload['handled'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onSetupPanel($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== self::PROVIDER) {
            return $payload;
        }
        if ((string)($payload['panel'] ?? '') !== 'sber_fl_creds') {
            return $payload;
        }
        $cfg = is_array($payload['cfg'] ?? null) ? $payload['cfg'] : [];
        $payload['html'] = View::capture('setup_creds', [
            'cfg' => $cfg,
            'stepId' => (string)($payload['step_id'] ?? 'oauth'),
        ], 'banks_sber_fl');
        $payload['handled'] = true;
        return $payload;
    }
}
