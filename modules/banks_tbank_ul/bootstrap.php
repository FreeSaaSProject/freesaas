<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/TbankUlClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}

BankProviders::register('tbank_ul', [
    'module' => 'banks_tbank_ul',
    'label_key' => 'banks_tbank_ul.module.name',
    'kind' => 'oauth',
    'unverified' => true,
    'client_class' => 'TbankUlClient',
]);

EventBus::on('banks.setup.steps', static function ($payload) {
    if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'tbank_ul') {
        return $payload;
    }
    if (!empty($payload['steps'])) {
        return $payload;
    }
    $payload['steps'] = [
        BanksSetupWizard::step('egress', 'banks.setup.step.egress', 'banks.setup.step.egress_hint', [], true, 'egress',
            ['read_egress'], 'banks.setup.agent.ask.egress', []),
        BanksSetupWizard::step('creds', 'banks.setup.tbank.creds', 'banks.setup.tbank.creds_hint', [], true, 'tbank_creds',
            ['save_settings'], 'banks.setup.agent.ask.tbank', []),
        BanksSetupWizard::step('connect', 'banks.setup.step.connect', 'banks.setup.step.connect_hint', [], true, 'connect',
            ['oauth_start'], 'banks.setup.agent.ask.connect', []),
    ];
    return $payload;
});
