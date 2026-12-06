<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/CardCsvStatementParser.php';

BankProviders::register('card_csv', [
    'module' => 'banks_card_csv',
    'label_key' => 'banks_card_csv.module.name',
    'kind' => 'file',
    'unverified' => false,
]);

BankStatementFormats::register('card_csv', [
    'label_key' => 'banks_card_csv.module.name',
    'extensions' => ['csv'],
    'sniff' => [CardCsvStatementParser::class, 'sniff'],
    'parse' => [CardCsvStatementParser::class, 'parse'],
    'day_slack' => 14,
    'skip_purpose' => true,
]);
