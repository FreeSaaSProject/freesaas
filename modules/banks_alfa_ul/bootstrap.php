<?php
declare(strict_types=1);

$clientPath = __DIR__ . '/lib/AlfaUlClient.php';
if (is_file($clientPath)) {
    require_once $clientPath;
}
require_once __DIR__ . '/lib/BanksAlfaCsr.php';
require_once __DIR__ . '/lib/BanksAlfaUlHub.php';

BankProviders::register('alfa_ul', BanksAlfaUlHub::registerMeta());

EventBus::on('banks.setup.steps', [BanksAlfaUlHub::class, 'onSetupSteps']);
EventBus::on('banks.setup.auto_complete', [BanksAlfaUlHub::class, 'onSetupAutoComplete']);
EventBus::on('banks.hub.panels', [BanksAlfaUlHub::class, 'onHubPanels']);
EventBus::on('banks.provider.configured', [BanksAlfaUlHub::class, 'onProviderConfigured']);
EventBus::on('banks.settings.form', [BanksAlfaUlHub::class, 'onSettingsForm']);
EventBus::on('banks.setup.panel', [BanksAlfaUlHub::class, 'onSetupPanel']);
EventBus::on('banks.integrations.ensure', [BanksAlfaUlHub::class, 'onIntegrationsEnsure']);
EventBus::on('banks.integration.creds', [BanksAlfaUlHub::class, 'onIntegrationCreds']);
EventBus::on('banks.oauth.start', [BanksAlfaUlHub::class, 'onOauthStart']);
EventBus::on('banks.oauth.before_exchange', [BanksAlfaUlHub::class, 'onBeforeExchange']);
EventBus::on('banks.oauth.after_connect', [BanksAlfaUlHub::class, 'onAfterConnect']);
EventBus::on('banks.oauth.access_token', [BanksAlfaUlHub::class, 'onAccessToken']);
EventBus::on('banks.oauth.scope_probe', [BanksAlfaUlHub::class, 'onScopeProbe']);
EventBus::on('banks.probe', [BanksAlfaUlHub::class, 'onProbe']);
EventBus::on('banks.csr.status', [BanksAlfaUlHub::class, 'onCsrStatus']);
EventBus::on('banks.csr.generate', [BanksAlfaUlHub::class, 'onCsrGenerate']);
EventBus::on('banks.csr.download', [BanksAlfaUlHub::class, 'onCsrDownload']);
EventBus::on('banks.status.extra', [BanksAlfaUlHub::class, 'onStatusExtra']);
