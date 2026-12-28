<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/TbankUlClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}
require_once __DIR__ . '/lib/BanksTbankUlHub.php';

BankProviders::register('tbank_ul', BanksTbankUlHub::registerMeta());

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
        BanksSetupWizard::step('creds', 'banks_tbank_ul.setup.creds', 'banks_tbank_ul.setup.creds_hint', [
            ['href' => 'https://business.tbank.ru/', 'label' => t('banks_tbank_ul.portal.cabinet')],
            ['href' => 'https://developer.tinkoff.ru/docs/intro/manuals/self-service-auth', 'label' => t('banks_tbank_ul.portal.token')],
            ['href' => 'https://developer.tinkoff.ru/tapi/', 'label' => t('banks_tbank_ul.portal.docs')],
        ], true, 'tbank_creds',
            ['save_settings'], 'banks_tbank_ul.setup.ask', [
                'https://business.tbank.ru/',
            ]),
        BanksSetupWizard::step('connect', 'banks.setup.step.connect', 'banks.setup.step.connect_hint', [], true, 'connect',
            ['oauth_start'], 'banks.setup.agent.ask.connect', []),
    ];
    return $payload;
});

EventBus::on('banks.settings.form', [BanksTbankUlHub::class, 'onSettingsForm']);
EventBus::on('banks.setup.panel', [BanksTbankUlHub::class, 'onSetupPanel']);
EventBus::on('banks.oauth.start', [BanksTbankUlHub::class, 'onOauthStart']);
EventBus::on('banks.oauth.access_token', [BanksTbankUlHub::class, 'onAccessToken']);
