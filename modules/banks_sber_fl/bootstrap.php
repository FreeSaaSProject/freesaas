<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/SberFlClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}

BankProviders::register('sber_fl', [
    'module' => 'banks_sber_fl',
    'label_key' => 'banks_sber_fl.module.name',
    'kind' => 'oauth',
    'unverified' => true,
    'client_class' => 'SberFlClient',
]);

EventBus::on('banks.setup.steps', static function ($payload) {
    if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'sber_fl') {
        return $payload;
    }
    if (!empty($payload['steps'])) {
        return $payload;
    }
    $payload['steps'] = [
        BanksSetupWizard::step('egress', 'banks.setup.step.egress', 'banks.setup.step.egress_hint', [], true, 'egress',
            ['read_egress'], 'banks.setup.agent.ask.egress', []),
        BanksSetupWizard::step('oauth', 'banks.setup.sber_fl.creds', 'banks.setup.sber_fl.creds_hint', [], true, 'sber_fl_creds',
            ['save_settings'], 'banks.setup.agent.ask.sber_fl', []),
        BanksSetupWizard::step('connect', 'banks.setup.step.connect', 'banks.setup.step.connect_hint', [], true, 'connect',
            ['oauth_start'], 'banks.setup.agent.ask.connect', []),
    ];
    return $payload;
});
