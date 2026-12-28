<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/TochkaClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}
require_once __DIR__ . '/lib/BanksTochkaHub.php';

BankProviders::register('tochka', BanksTochkaHub::registerMeta());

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
        BanksSetupWizard::step('sandbox_or_oauth', 'banks_tochka.setup.creds', 'banks_tochka.setup.creds_hint', [
            ['href' => 'https://id.tochka.com/cabinet/oauth-apps/new', 'label' => t('banks_tochka.portal.oauth_new')],
            ['href' => 'https://id.tochka.com/cabinet/oauth-apps', 'label' => t('banks_tochka.portal.oauth_list')],
            ['href' => 'https://developers.tochka.com/docs/tochka-api/', 'label' => t('banks_tochka.portal.docs')],
        ], true, 'tochka_creds',
            ['save_settings'], 'banks_tochka.setup.ask', [
                'https://id.tochka.com/cabinet/oauth-apps/new',
                'https://id.tochka.com/cabinet/oauth-apps',
            ]),
        BanksSetupWizard::step('connect', 'banks.setup.step.connect', 'banks.setup.step.connect_hint', [], true, 'connect',
            ['oauth_start'], 'banks.setup.agent.ask.connect', []),
    ];
    return $payload;
});

EventBus::on('banks.settings.form', [BanksTochkaHub::class, 'onSettingsForm']);
EventBus::on('banks.setup.panel', [BanksTochkaHub::class, 'onSetupPanel']);
EventBus::on('banks.oauth.start', [BanksTochkaHub::class, 'onOauthStart']);
EventBus::on('banks.oauth.access_token', [BanksTochkaHub::class, 'onAccessToken']);
