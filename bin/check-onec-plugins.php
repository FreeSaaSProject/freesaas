#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Every 1C configuration plugin (module.json `type: onec`), no database needed:
 * - declares itself correctly (requires the hub, owns no tables, leaves tables on uninstall, ru/en/zh name and
 *   summary) and answers the contract of `OnecConfiguration` (OnecConfigurations::validate);
 * - its synthetic fixtures run through the hub's field policy and its own `map()`: every entity produces rows
 *   for the right sink, an unposted / deleted document produces none, a record full of junk never throws;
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
foreach (['OnecConfigurations', 'OnecValue', 'OnecProjector'] as $lib) {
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

$sinkSection = ['client' => ['external_id'], 'staff' => ['external_id'], 'service' => ['external_id', 'name'], 'procedure' => ['external_id', 'dtstart'], 'cash_move' => ['external_id', 'summ', 'dt'], 'refund' => ['external_id', 'summ', 'dt']];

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
            foreach ($records as $rec) {
                try {
                    $proj = OnecProjector::project($plan, (array)$rec, $def);
                    $allowed = array_merge(['external_id'], array_keys($plan['map']));
                    if (array_diff(array_keys($proj), $allowed) !== []) {
                        $assert(false, "{$id}.{$entity}: the projection holds an unlisted key");
                    }
                    $row = $config->map($entity, $proj);
                    if ($row !== null) {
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
        $assert($config->map($entity, $base) !== null, "{$id}.{$entity}: a posted document maps");
        $assert($config->map($entity, ['posted' => false] + $base) === null, "{$id}.{$entity}: an unposted document is skipped");
        $assert($config->map($entity, ['deletion_mark' => true] + $base) === null, "{$id}.{$entity}: a document marked for deletion is skipped");
    }
}

echo $failed === 0 ? "\nAll onec-plugin checks passed\n" : "\n{$failed} check(s) FAILED\n";
exit($failed === 0 ? 0 : 1);
