<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/SberUlClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}

BankProviders::register('sber_ul', [
    'module' => 'banks_sber_ul',
    'label_key' => 'banks_sber_ul.module.name',
    'kind' => 'oauth',
    'unverified' => true,
    'client_class' => 'SberUlClient',
    'settings_keys' => [
        'sber_ul_client_id',
        'sber_ul_client_secret',
        'sber_ul_redirect_uri',
    ],
    'secret_keys' => ['sber_ul_client_secret'],
    'portal_links' => [
        ['url' => 'https://developers.sber.ru/portal/products/sber-api', 'label_key' => 'banks_sber_ul.portal.sber_api'],
        ['url' => 'https://developers.sber.ru/docs/ru/sber-api/start/oauth', 'label_key' => 'banks_sber_ul.portal.sber_oauth'],
    ],
    'creds' => static function (): array {
        return [
            'client_id' => trim((string)BanksConfig::get('sber_ul_client_id', '')),
            'client_secret' => trim((string)BanksConfig::get('sber_ul_client_secret', '')),
            'redirect_uri' => trim((string)BanksConfig::get('sber_ul_redirect_uri', '')),
            'scope' => trim((string)BanksConfig::get(
                'sber_ul_scope',
                'openid GET_STATEMENT_ACCOUNT GET_CLIENT_ACCOUNTS'
            )),
            'auth_base' => rtrim(trim((string)BanksConfig::get('sber_ul_auth_base', 'https://sbi.sberbank.ru:9443')), '/'),
            'token_url' => trim((string)BanksConfig::get(
                'sber_ul_token_url',
                'https://fintech.sberbank.ru:9443/ic/sso/api/v2/oauth/token'
            )),
            'api_base' => rtrim(trim((string)BanksConfig::get('sber_ul_api_base', 'https://fintech.sberbank.ru:9443')), '/'),
            'sandbox' => false,
        ];
    },
]);

EventBus::on('banks.setup.steps', static function ($payload) {
    if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'sber_ul') {
        return $payload;
    }
    if (!empty($payload['steps'])) {
        return $payload;
    }
    $payload['steps'] = BanksSetupWizard::stepsOauthSimple(
        'banks.setup.step.oauth',
        'banks_sber_ul.setup.oauth_hint',
        'banks_sber_ul.setup.ask'
    );
    return $payload;
});
