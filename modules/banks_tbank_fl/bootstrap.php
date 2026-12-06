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
