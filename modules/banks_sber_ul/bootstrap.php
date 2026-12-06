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
        'banks.setup.sber.oauth_hint',
        'banks.setup.agent.ask.sber'
    );
    return $payload;
});
