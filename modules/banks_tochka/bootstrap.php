<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/TochkaClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}

BankProviders::register('tochka', [
    'module' => 'banks_tochka',
    'label_key' => 'banks_tochka.module.name',
    'kind' => 'oauth',
    'unverified' => false,
    'client_class' => 'TochkaClient',
]);

EventBus::on('banks.setup.steps', static function ($payload) {
    if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'tochka') {
        return $payload;
    }
    if (!empty($payload['steps'])) {
        return $payload;
    }
    $payload['steps'] = [
        BanksSetupWizard::step('egress', 'banks.setup.step.egress', 'banks.setup.step.egress_hint', [], true, 'egress',
            ['read_egress'], 'banks.setup.agent.ask.egress', []),
        BanksSetupWizard::step('sandbox_or_oauth', 'banks.setup.tochka.creds', 'banks.setup.tochka.creds_hint', [], true, 'tochka_creds',
            ['save_settings'], 'banks.setup.agent.ask.tochka', []),
        BanksSetupWizard::step('connect', 'banks.setup.step.connect', 'banks.setup.step.connect_hint', [], true, 'connect',
            ['oauth_start'], 'banks.setup.agent.ask.connect', []),
    ];
    return $payload;
});
