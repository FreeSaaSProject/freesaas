<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/Bank1cParser.php';
require_once __DIR__ . '/lib/Banks1cMailInbound.php';

BankProviders::register('1c_client_bank', [
    'module' => 'banks_1c_file',
    'label_key' => 'banks_1c_file.module.name',
    'kind' => 'file',
    'unverified' => false,
]);

BankStatementFormats::register('1c_client_bank', [
    'label_key' => 'banks_1c_file.module.name',
    'extensions' => ['txt'],
    'sniff' => [Bank1cParser::class, 'sniff'],
    'parse' => [Bank1cParser::class, 'parse'],
    'day_slack' => 3,
    'skip_purpose' => false,
]);

EventBus::on('mail.inbound.route', [Banks1cMailInbound::class, 'onInboundRoute']);
