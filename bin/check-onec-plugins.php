#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Every 1C configuration plugin (module.json `type: onec`), no database needed:
 * - declares itself correctly (requires the hub, owns no tables, leaves tables on uninstall, ru/en/zh name and
 *   summary) and answers the contract of `OnecConfiguration` (OnecConfigurations::validate);
 * - its synthetic fixtures run through the hub's field policy and its own `map()`: every entity produces rows
 *   for the right sink, an unposted / deleted document is not imported as a new row, a record full of junk never throws;
 * - in the pseudonymized mode the rows survive `ImportMinimizer` (which refuses a denied key) and the projected
 *   record never contains a field the plugin did not list;
 * A new plugin is picked up automatically; nothing here is specific to a configuration.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";

        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

$root = dirname(__DIR__);
require_once $root . '/modules/import/lib/ImportDataMode.php';
require_once $root . '/modules/import/lib/Pseudonymizer.php';
require_once $root . '/modules/import/lib/ImportMinimizer.php';
foreach (['OnecConfigurations', 'OnecValue', 'OnecProjector', 'OnecODataTransport', 'OnecMockTransport', 'OnecLookups'] as $lib) {
    require_once $root . '/modules/onec/lib/' . $lib . '.php';
}

$plugins = [];
foreach (glob($root . '/modules/*/module.json') ?: [] as $file) {
    $j = json_decode((string)file_get_contents($file), true);
    if (is_array($j) && ($j['type'] ?? '') === 'onec') {
        $plugins[(string)$j['id']] = $j;
    }
}
$assert(count($plugins) >= 2, 'the repository ships at least two onec plugins (' . implode(', ', array_keys($plugins)) . ')');

$sinkSection = [
    'branch' => ['external_id', 'title'], 'unit' => ['external_id', 'title'], 'procedure_type' => ['external_id', 'title'],
    'category' => ['external_id', 'title'], 'cabinet' => ['external_id'], 'promo_source' => ['external_id', 'title'],
    'price' => ['external_id', 'price'], 'norm' => ['external_id', 'service_external_id', 'material_external_id', 'qty'],
    'stock' => ['external_id', 'title'],
    'ins_kind' => ['external_id', 'title'], 'ins_agree' => ['external_id', 'title'],
    'ins_policy' => ['external_id'], 'ins_visit' => ['external_id', 'dt'],
    'shift' => ['external_id', 'staff_external_id'], 'appointment' => ['external_id', 'dtstart'],
    'certificate' => ['external_id', 'sale_amount'], 'accrual' => ['external_id', 'staff_external_id', 'summ', 'dt'],
    'call' => ['external_id', 'dt'],
'client' => ['external_id'], 'staff' => ['external_id'], 'service' => ['external_id', 'name'], 'procedure' => ['external_id', 'dtstart'], 'cash_move' => ['external_id', 'summ', 'dt'], 'refund' => ['external_id', 'summ', 'dt']];

foreach ($plugins as $id => $j) {
    echo "-- {$id}\n";
    $assert(isset($j['requires']['onec']) && ($j['tables'] ?? null) === [] && ($j['uninstall']['strategy'] ?? '') === 'leave_tables', "{$id}: requires the hub, owns no tables, leaves tables on uninstall");
    $assert(($j['catalog']['maturity'] ?? '') === 'alpha' || ($j['catalog']['maturity'] ?? '') === 'beta', "{$id}: declares a maturity");
    foreach (['en', 'ru', 'zh'] as $loc) {
        $lang = (array)(is_file("{$root}/modules/{$id}/lang/{$loc}.php") ? require "{$root}/modules/{$id}/lang/{$loc}.php" : []);
        $assert(($lang["{$id}.module.name"] ?? '') !== '' && ($lang["{$id}.module.summary"] ?? '') !== '' && ($lang["{$id}.module.description"] ?? '') !== '', "{$id}: {$loc} name, description and summary");
    }

    $boot = $root . "/modules/{$id}/bootstrap.php";
    $assert(is_file($boot) && str_contains((string)file_get_contents($boot), 'OnecConfigurations::register('), "{$id}: bootstrap registers the configuration");
    OnecConfigurations::reset();
    if (!function_exists('base_path')) {
        echo "FAIL base_path() missing\n";
        $failed++;
        continue;
    }
    // include (not require_once): an enabled module was already booted, and the registry was just reset
    include $boot;
    $config = OnecConfigurations::get($id);
    $assert($config instanceof OnecConfiguration, "{$id}: the registry returns the configuration");
    if (!$config instanceof OnecConfiguration) {
        continue;
    }
    $problems = OnecConfigurations::validate($config);
    $assert($problems === [], "{$id}: passes the contract" . ($problems ? ' (' . implode('; ', $problems) . ')' : ''));
    $assert($config->id() === $id, "{$id}: the configuration id equals the module id");
    $defs = OnecConfigurations::entityDefs($config);
    $fixtures = $config->fixtures();
    $assert($fixtures !== [], "{$id}: ships fixtures");
    $mock = new OnecMockTransport($fixtures);
    $context = static function (array $def, array $plan, array $records, bool $pseudo) use ($mock): array {
        OnecLookups::reset('2026-05-01');
        $full = OnecLookups::full($mock, $def, $pseudo);
        $page = array_map(static fn ($rec): array => OnecProjector::project($plan, (array)$rec, $def), $records);
        $scoped = OnecLookups::scoped($mock, $def, $page, $pseudo);
        $ctx = [];
        $lookups = $full['data'] + $scoped['data'];
        if ($lookups !== []) {
            $ctx['_lookups'] = $lookups;
        }
        if (!$pseudo) {
            $ctx['_identified'] = 1;
        }
        return $ctx;
    };
    foreach ($defs as $entity => $def) {
        $set = (string)$def['set'];
        $records = $fixtures[$set] ?? [];
        $assert($records !== [], "{$id}.{$entity}: fixtures exist for the set {$set}");
        foreach ([false, true] as $pseudo) {
            $plan = OnecProjector::plan($def, $pseudo, false);
            $listed = array_merge([(string)$def['key']], ($def['cursor']['type'] ?? '') === 'datetime' ? [(string)$def['cursor']['field']] : [], array_column($def['fields'], 'src'));
            $assert(array_diff($plan['select'], $listed) === [], "{$id}.{$entity}: " . ($pseudo ? 'pseudonymized' : 'identified') . ' select is a subset of the listed fields');
            $rows = 0;
            $threw = false;
            $ctx = $context($def, $plan, $records, $pseudo);
            $len = strlen(OnecODataTransport::query(['select' => $plan['select'], 'key' => (string)$def['key'], 'cursor_field' => (string)($def['cursor']['field'] ?? ''), 'after' => '2026-01-01T00:00:00', 'top' => 500, 'skip' => 100000]))
                + strlen(rawurlencode($set));
            $assert($len < 1700, "{$id}.{$entity}: the request URL fits ({$len})");
            foreach ($records as $rec) {
                try {
                    $proj = OnecProjector::project($plan, (array)$rec, $def);
                    $allowed = array_merge(['external_id'], array_keys($plan['map']));
                    if (array_diff(array_keys($proj), $allowed) !== []) {
                        $assert(false, "{$id}.{$entity}: the projection holds an unlisted key");
                    }
                    $out = $config->map($entity, $proj + $ctx);
                    foreach ($out !== null && isset($out['_rows']) ? $out['_rows'] : ($out === null ? [] : [$out]) as $row) {
                        $rows++;
                        foreach ($sinkSection[$def['sink']] as $need) {
                            if (!array_key_exists($need, $row) || $row[$need] === '' || $row[$need] === null) {
                                $assert(false, "{$id}.{$entity}: a mapped row lacks `{$need}`");
                                break;
                            }
                        }
                        if ($pseudo && $def['sink'] !== 'service') {
                            // the sink's minimiser must accept it and leave nothing denied behind
                            $min = ImportMinimizer::row($def['sink'] === 'refund' ? 'cash_move' : (string)$def['sink'], $row + ($def['sink'] === 'cash_move' || $def['sink'] === 'refund' ? ['account_id' => 1, 'type_id' => 1] : []), $id, 'zz');
                            // staff keep a GENERATED name and login (Specialist …, ps_…), nothing else denied survives
                            $bad = array_diff(array_intersect(array_keys($min), ImportMinimizer::DENY), $def['sink'] === 'staff' ? ['name', 'login'] : []);
                            if ($bad !== []) {
                                $assert(false, "{$id}.{$entity}: the minimised row keeps a denied key (" . implode(',', $bad) . ')');
                            }
                        }
                    }
                } catch (Throwable $e) {
                    $threw = true;
                    echo '  threw: ' . get_class($e) . ' on ' . $entity . "\n";
                }
            }
            $assert(!$threw, "{$id}.{$entity}: " . ($pseudo ? 'pseudonymized' : 'identified') . ' mapping does not throw on the fixtures');
            $assert($rows > 0, "{$id}.{$entity}: " . ($pseudo ? 'pseudonymized' : 'identified') . " mapping produces rows ({$rows})");
        }

        // junk never throws
        $junk = [[], ['external_id' => ''], ['external_id' => 'x', 'posted' => 'maybe', 'amount' => 'abc', 'date' => 'not a date'], ['external_id' => ['a'], 'name' => str_repeat('я', 5000)]];
        $threw = false;
        foreach ($junk as $f) {
            try {
                $config->map($entity, array_map(static fn ($v) => is_array($v) ? '' : $v, $f));
            } catch (Throwable $e) {
                $threw = true;
            }
        }
        $assert(!$threw, "{$id}.{$entity}: map() survives junk input");
        $assert($config->map('no_such_entity', ['external_id' => 'x']) === null, "{$id}: map() of an unknown entity is null");
    }

    // a document that is not posted (or marked for deletion) is never a ledger move or a visit
    foreach ($defs as $entity => $def) {
        if (!isset($def['fields']['posted'])) {
            continue;
        }
        $at = date('Y-m-d\TH:i:s', time() - 86400);
        $base = ['external_id' => 'x1', 'date' => $at, 'date_start' => $at, 'amount' => 100, 'posted' => true, 'deletion_mark' => false, 'duration' => 1800];
        if ($config->map($entity, $base) === null) {
            // the plugin needs more than the generic sample (operation kind, tabular lines): take a fixture that maps
            $plan = OnecProjector::plan($def, false, false);
            $ctx = $context($def, $plan, $fixtures[(string)$def['set']] ?? [], false);
            foreach ($fixtures[(string)$def['set']] ?? [] as $rec) {
                $proj = ['posted' => true, 'deletion_mark' => false] + OnecProjector::project($plan, (array)$rec, $def) + $ctx;
                if ($config->map($entity, $proj) !== null) {
                    $base = $proj;
                    break;
                }
            }
        }
        $assert($config->map($entity, $base) !== null, "{$id}.{$entity}: a posted document maps");
        $unposted = $config->map($entity, ['posted' => false] + $base);
        $deleted = $config->map($entity, ['deletion_mark' => true] + $base);
        $assert($unposted === null || !empty($unposted['cancelled']), "{$id}.{$entity}: an unposted document is not imported as a new row");
        $assert($deleted === null || !empty($deleted['cancelled']), "{$id}.{$entity}: a document marked for deletion is not imported as a new row");
    }
}

$bit = OnecConfigurations::get('onec_bit_umc');
if ($bit !== null) {
    $visit = $bit->map('visit', [
        'external_id' => 'v1', 'operation' => 'ПродажаКлиенту', 'posted' => true, 'deletion_mark' => false,
        'date' => '2026-05-01T10:00:00', 'date_start' => '2026-05-01T10:00:00', 'date_end' => '2026-05-01T10:30:00',
        'amount' => 2500, 'line_service' => ['s1'], 'line_amount' => [2900], 'line_doctor' => ['d1'],
        'patient_ref' => 'p1', 'doctor_ref' => 'd1',
    ]);
    $assert(is_array($visit) && (float)($visit['summ'] ?? 0) === 2500.0, 'bit.umc visit sum comes from the document header when the header is filled');
    $fallback = $bit->map('visit', [
        'external_id' => 'v2', 'operation' => 'ПродажаКлиенту', 'posted' => true, 'deletion_mark' => false,
        'date' => '2026-05-01T10:00:00', 'date_start' => '2026-05-01T10:00:00',
        'line_service' => ['s1'], 'line_amount' => [1800], 'patient_ref' => 'p1',
    ]);
    $assert(is_array($fallback) && (float)($fallback['summ'] ?? 0) === 1800.0, 'bit.umc visit sum falls back to the lines when the header is empty');
    $zero = $bit->map('visit', [
        'external_id' => 'v3', 'operation' => 'ПродажаКлиенту', 'posted' => true, 'deletion_mark' => false,
        'date' => '2026-05-01T10:00:00', 'date_start' => '2026-05-01T10:00:00',
        'amount' => 0, 'line_service' => ['s1'], 'line_amount' => [1800], 'patient_ref' => 'p1',
    ]);
    $assert(is_array($zero) && (float)($zero['summ'] ?? -1) === 0.0, 'bit.umc visit sum keeps a zero document header');
    $refund = $bit->map('refund', [
        'external_id' => 'r1', 'operation' => 'ВозвратКлиенту', 'posted' => true, 'deletion_mark' => false,
        'date' => '2026-05-05T13:00:00', 'amount' => 2580, 'payment_kind' => [], 'payment_amount' => [],
    ]);
    $assert(is_array($refund) && (float)($refund['summ'] ?? 0) === 2580.0, 'bit.umc refund without a cash or card line uses the document sum');
    $cancel = $bit->map('visit', [
        'external_id' => 'v1', 'operation' => 'ПродажаКлиенту', 'posted' => false, 'deletion_mark' => false,
        'date_start' => '2026-05-01T10:00:00',
    ]);
    $assert(is_array($cancel) && !empty($cancel['cancelled']), 'bit.umc unposted sale maps to a cancel row');
    $company = $bit->map('payment', [
        'external_id' => 'p-company', 'operation' => 'ПродажаКлиенту', 'posted' => true, 'deletion_mark' => false,
        'date' => '2026-05-05T12:00:00', 'payment_kind' => ['ЗаСчетФирмы'], 'payment_amount' => [4590],
    ]);
    $assert(is_array($company) && !empty($company['cancelled']) && (float)($company['pay_company'] ?? 0) === 4590.0 && (float)($company['summ'] ?? -1) === 0.0, 'bit.umc company payment is counted and not written as cash');
    $expense = $bit->map('expense', [
        'external_id' => 'e1', 'posted' => true, 'paid' => true, 'paid_at' => '2026-05-05T12:00:00',
        'amount' => 1000, 'number' => '1', 'branch_ref' => 'b1',
    ]);
    $assert(is_array($expense) && !isset($expense['branch_external_id']) && (float)($expense['summ'] ?? 0) === 1000.0, 'bit.umc outgoing payment stays off the branch cash account');
}

echo $failed === 0 ? "\nAll onec-plugin checks passed\n" : "\n{$failed} check(s) FAILED\n";
exit($failed === 0 ? 0 : 1);
