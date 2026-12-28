<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/TbankFlClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}

BankProviders::register('tbank_fl', [
    'module' => 'banks_tbank_fl',
    'label_key' => 'banks_tbank_fl.module.name',
    'kind' => 'oauth',
    'unverified' => true,
    'client_class' => 'TbankFlClient',
    'settings_keys' => [
        'tbank_fl_client_id',
        'tbank_fl_client_secret',
        'tbank_fl_redirect_uri',
    ],
    'secret_keys' => ['tbank_fl_client_secret'],
    'portal_links' => [
        ['url' => 'https://developer.tinkoff.ru/docs/intro/partner/tid', 'label_key' => 'banks_tbank_fl.portal.tid'],
        ['url' => 'https://developer.tinkoff.ru/tapi/', 'label_key' => 'banks_tbank_fl.portal.docs'],
    ],
    'creds' => static function (): array {
        return [
            'client_id' => trim((string)BanksConfig::get('tbank_fl_client_id', '')),
            'client_secret' => trim((string)BanksConfig::get('tbank_fl_client_secret', '')),
            'redirect_uri' => trim((string)BanksConfig::get('tbank_fl_redirect_uri', '')),
            'scope' => trim((string)BanksConfig::get('tbank_fl_scope', 'opensme/individual/accounts/debit/get')),
            'auth_base' => rtrim(trim((string)BanksConfig::get('tbank_fl_auth_base', 'https://id.tbank.ru')), '/'),
            'token_url' => trim((string)BanksConfig::get('tbank_fl_token_url', 'https://id.tbank.ru/auth/token')),
            'api_base' => rtrim(trim((string)BanksConfig::get('tbank_fl_api_base', 'https://business.tbank.ru/openapi')), '/'),
            'sandbox' => false,
        ];
    },
]);

EventBus::on('banks.setup.steps', static function ($payload) {
    if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'tbank_fl') {
        return $payload;
    }
    if (!empty($payload['steps'])) {
        return $payload;
    }
    $payload['steps'] = BanksSetupWizard::stepsOauthSimple(
        'banks.setup.step.oauth',
        'banks.setup.oauth_hint',
        'banks.setup.agent.ask.oauth'
    );
    return $payload;
});
