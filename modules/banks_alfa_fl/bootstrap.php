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
