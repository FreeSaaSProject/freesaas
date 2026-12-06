<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/BankCsvStatementParser.php';

BankProviders::register('bank_csv', [
    'module' => 'banks_csv',
    'label_key' => 'banks_csv.module.name',
    'kind' => 'file',
    'unverified' => false,
]);

BankStatementFormats::register('bank_csv', [
    'label_key' => 'banks_csv.module.name',
    'extensions' => ['csv'],
    'sniff' => [BankCsvStatementParser::class, 'sniff'],
    'parse' => [BankCsvStatementParser::class, 'parse'],
    'day_slack' => 3,
    'skip_purpose' => false,
]);
