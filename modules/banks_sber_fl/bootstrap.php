<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/SberFlClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}
require_once __DIR__ . '/lib/BanksSberFlHub.php';

BankProviders::register('sber_fl', BanksSberFlHub::registerMeta());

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
        BanksSetupWizard::step('oauth', 'banks_sber_fl.setup.creds', 'banks_sber_fl.setup.creds_hint', [], true, 'sber_fl_creds',
            ['save_settings'], 'banks_sber_fl.setup.ask', []),
        BanksSetupWizard::step('connect', 'banks.setup.step.connect', 'banks.setup.step.connect_hint', [], true, 'connect',
            ['oauth_start'], 'banks.setup.agent.ask.connect', []),
    ];
    return $payload;
});

EventBus::on('banks.settings.form', [BanksSberFlHub::class, 'onSettingsForm']);
EventBus::on('banks.setup.panel', [BanksSberFlHub::class, 'onSetupPanel']);
