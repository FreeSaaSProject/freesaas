<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/AlfaFlClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}

BankProviders::register('alfa_fl', [
    'module' => 'banks_alfa_fl',
    'label_key' => 'banks_alfa_fl.module.name',
    'kind' => 'oauth',
    'unverified' => true,
    'client_class' => 'AlfaFlClient',
    'settings_keys' => [
        'alfa_fl_sandbox',
        'alfa_fl_client_id',
        'alfa_fl_client_secret',
        'alfa_fl_redirect_uri',
        'alfa_fl_scope',
    ],
    'secret_keys' => ['alfa_fl_client_secret'],
    'checkbox_keys' => ['alfa_fl_sandbox'],
    'portal_links' => [
        ['url' => 'https://developers.alfabank.ru/', 'label_key' => 'banks_alfa_fl.portal.dev'],
        ['url' => 'https://alfabank.ru/sme/alfaapi/', 'label_key' => 'banks_alfa_fl.portal.api'],
    ],
    'creds' => static function (): array {
        $sandbox = (int)BanksConfig::get('alfa_fl_sandbox', 0) === 1;
        if ($sandbox) {
            $authBase = 'https://id-sandbox.alfabank.ru';
            $tokenUrl = 'https://sandbox.alfabank.ru/oidc/token';
            $apiBase = 'https://sandbox.alfabank.ru';
        } else {
            $authBase = rtrim(trim((string)BanksConfig::get('alfa_fl_auth_base', 'https://id.alfabank.ru')), '/')
                ?: 'https://id.alfabank.ru';
            $tokenUrl = trim((string)BanksConfig::get('alfa_fl_token_url', 'https://baas.alfabank.ru/oidc/token'))
                ?: 'https://baas.alfabank.ru/oidc/token';
            $apiBase = rtrim(trim((string)BanksConfig::get('alfa_fl_api_base', 'https://baas.alfabank.ru')), '/')
                ?: 'https://baas.alfabank.ru';
        }
        return [
            'client_id' => trim((string)BanksConfig::get('alfa_fl_client_id', '')),
            'client_secret' => trim((string)BanksConfig::get('alfa_fl_client_secret', '')),
            'redirect_uri' => trim((string)BanksConfig::get('alfa_fl_redirect_uri', '')),
            'scope' => trim((string)BanksConfig::get('alfa_fl_scope', 'openid accounts operations-history')),
            'auth_base' => $authBase,
            'token_url' => $tokenUrl,
            'api_base' => $apiBase,
            'sandbox' => $sandbox,
        ];
    },
]);

EventBus::on('banks.setup.steps', static function ($payload) {
    if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'alfa_fl') {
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
