<?php
declare(strict_types=1);

/** PHP answers for parity.js: the same moves are repeated by the browser runner. */
$root = dirname(__DIR__, 3);
require_once $root . '/app/bootstrap.php';
foreach (['PlannerFormulas', 'PlannerModel', 'PlannerBaseline'] as $cls) {
    require_once $root . '/modules/planner/lib/' . $cls . '.php';
}
$base = require __DIR__ . '/fixture_base.php';
$start = PlannerBaseline::freshState($base)['scenarios']['base'];
$v = PlannerModel::evaluate($base, $start)['values'];
$rows = ['ads', 'cpl', 'leads', 'conversion', 'clients_new', 'clients_repeat', 'clients_rebook', 'rebook_share', 'visits',
    'avg_check', 'programs', 'load_pct', 'cash', 'profit', 'owner'];
foreach ($base['articles'] as $a) {
    $rows[] = 'fund:' . $a['id'];
    $v['fund:' . $a['id']] = $a['amount'];
}
$lockSets = ['default' => $start['locks'], 'ads' => ['ads' => true] + $start['locks'], 'none' => array_fill_keys(array_keys($start['locks']), false)];
foreach (PlannerModel::presets() as $name => $p) {
    $lockSets[$name] = $p['locks'];
}
$cases = [];
foreach ($lockSets as $set => $locks) {
    foreach ($rows as $row) {
        foreach ([0.75, 1.1, 1.6] as $f) {
            $value = round((float)$v[$row] * $f, 4);
            $moved = PlannerModel::drag($base, ['locks' => $locks] + $start, $row, $value);
            $cases[] = ['set' => $set, 'row' => $row, 'value' => $value, 'ok' => $moved['ok'], 'values' => $moved['result']['values'],
                'funds' => array_column($moved['result']['funds'], 'amount', 'id')];
        }
    }
}
file_put_contents(__DIR__ . '/fixture.json', json_encode([
    'formulas' => PlannerFormulas::compiled(), 'base' => $base, 'scenario' => $start, 'locks' => $lockSets, 'cases' => $cases,
], JSON_UNESCAPED_UNICODE));
echo 'fixture written: ' . count($cases) . " moves\n";
