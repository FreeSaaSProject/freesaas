<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/AlfaUlClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}
require_once __DIR__ . '/lib/BanksAlfaUlHub.php';

BankProviders::register('alfa_ul', [
    'module' => 'banks_alfa_ul',
    'label_key' => 'banks_alfa_ul.module.name',
    'kind' => 'oauth',
    'unverified' => false,
    'client_class' => 'AlfaUlClient',
]);

EventBus::on('banks.setup.steps', [BanksAlfaUlHub::class, 'onSetupSteps']);
EventBus::on('banks.setup.auto_complete', [BanksAlfaUlHub::class, 'onSetupAutoComplete']);
EventBus::on('banks.hub.panels', [BanksAlfaUlHub::class, 'onHubPanels']);
EventBus::on('banks.provider.configured', [BanksAlfaUlHub::class, 'onProviderConfigured']);
