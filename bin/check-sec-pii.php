#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Security regressions: client PII in JSON/MCP lists must follow the same
 * rule as the HTML list (ClientsRepository::canViewPii).
 * No DB writes, no session needed.
 *
 * Exit: 0 ok, 1 fail
 */
if (!is_dir(dirname(__DIR__) . '/modules/clients')) {
    echo "SKIP modules/clients is not on disk\n";
    exit(0);
}

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/modules/clients/lib/ClientsRepository.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";
        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

$row = [
    'id' => 7, 'name' => 'Synthetic Client', 'tel' => '79990000000', 'mail' => 'x@example.invalid',
    'passport_serie' => '1234', 'passport_number' => '567890', 'passport_issued_by' => 'OVD',
    'passport_issued_at' => '2000-01-01', 'passport_birthday' => '1990-01-01',
    'address_passport' => 'Addr 1', 'address_fact' => 'Addr 2', 'birthday' => '1990-01-01',
    'status_id' => 2,
];

$masked = ClientsRepository::maskPiiRow($row, false);
foreach (ClientsRepository::LIST_PII_FIELDS as $f) {
    $assert(!array_key_exists($f, $masked), "masked without PII access: {$f}");
}
$assert(($masked['id'] ?? 0) === 7 && ($masked['name'] ?? '') === 'Synthetic Client', 'id/name kept (list shows them)');
$assert(($masked['birthday'] ?? '') === '1990-01-01', 'birthday kept (list column is not PII-gated)');
$assert(ClientsRepository::maskPiiRow($row, true) === $row, 'unchanged with PII access');

// Wiring: listForAgent must go through the mask (guards against a refactor dropping it).
$src = (string)file_get_contents(dirname(__DIR__) . '/modules/clients/lib/ClientsRepository.php');
$assert(
    (bool)preg_match('/function listForAgent\(.*?maskPiiRow\(\$row,\s*\$viewPii\)/s', $src),
    'listForAgent applies maskPiiRow with canViewPii()'
);

exit($failed > 0 ? 1 : 0);
