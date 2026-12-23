<?php
declare(strict_types=1);

/**
 * Model checks that do not need the database: the formula registry, links between rows, locks, goal seek.
 * Run: php modules/planner/tests/model_check.php
 */
$root = dirname(__DIR__, 3);
require_once $root . '/app/bootstrap.php';
foreach (['PlannerFormulas', 'PlannerModel', 'PlannerBaseline'] as $cls) {
    require_once $root . '/modules/planner/lib/' . $cls . '.php';
}

$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$fail): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $fail++;
    }
};
$near = static fn($a, $b, float $eps = 0.5): bool => abs((float)$a - (float)$b) <= $eps;
$base = require __DIR__ . '/fixture_base.php';

// ---- registry: every name exists, results are calculated before they are used, relations agree with the formulas
$def = PlannerFormulas::compiled();
$known = array_fill_keys(array_merge(array_keys($base), array_keys($def['causes'])), true);
foreach (array_keys($def['calc']) as $id) {
    if (!isset($base[$id]) || !in_array($id, ['cash', 'services', 'visits'], true)) {
        unset($known[$id]);
    }
}
$unknown = [];
foreach ($def['calc'] as $id => $node) {
    foreach ($node['rpn'] as [$k, $v]) {
        if ($k === 'v' && !isset($known[$v])) {
            $unknown[] = "$id: $v";
        }
    }
    $known[$id] = true;
}
$assert($unknown === [], 'formulas use known names in order' . ($unknown ? ': ' . implode(', ', $unknown) : ''));
$start = PlannerBaseline::freshState($base)['scenarios']['base'];
$ev = PlannerModel::evaluate($base, $start);
$bad = [];
foreach ($def['relations'] as $name => $rel) {
    foreach ($rel['rpn'] as $var => $rpn) {
        if (!$near(PlannerFormulas::run($rpn, $ev['values']), $ev['values'][$var], 0.01)) {
            $bad[] = "$name.$var";
        }
    }
}
$assert($bad === [], 'relations hold for every member' . ($bad ? ': ' . implode(', ', $bad) : ''));
$assert(PlannerFormulas::run(PlannerFormulas::compile('2 + 3 * (4 - 1) / 9'), []) === 3.0, 'operator order and brackets');

$fund = static function (array $result, int $id): float {
    foreach ($result['funds'] as $f) {
        if ($f['id'] === $id) {
            return (float)$f['amount'];
        }
    }
    return -1.0;
};
$v = $ev['values'];
$assert($near($v['cash'], 1450000) && $near($v['visits'], 700) && $near($v['ads'], 100000) && $near($v['load_pct'], 70), 'baseline reconciles');
$assert($near(array_sum(array_column($ev['directions'], 'amount')), $v['services']), 'directions sum to services');
$assert($near($v['profit'], $v['cash'] - array_sum(array_column($ev['funds'], 'amount')), 0.02), 'profit = cash − funds');
$holds = array_column($ev['funds'], 'hold', 'id');
$assert($holds === [1 => 'ads', 2 => 'services', 3 => 'payroll', 4 => 'visits', 5 => 'amount', 6 => 'payroll', 7 => 'amount', 8 => 'cash'], 'articles are linked by the rules');

// ---- lead price: the budget buys more leads
foreach ([false, true] as $adsLocked) {
    $s = $start;
    $s['locks']['ads'] = $adsLocked;
    $r = PlannerModel::drag($base, $s, 'cpl', 400)['result'];
    $tag = $adsLocked ? ' (ads locked)' : ' (ads free)';
    $assert($near($r['values']['ads'], 100000) && $near($r['values']['leads'], 250), 'cheaper lead: same ads, more leads' . $tag);
    $assert($near($r['values']['clients_new'], 125) && $near($r['values']['load_pct'], 75), 'cheaper lead: more new clients and load' . $tag);
    $assert($fund($r, 2) > $fund($ev, 2) && $fund($r, 3) > $fund($ev, 3), 'cheaper lead: payroll and insurance grow' . $tag);
}
$s = $start;
$s['locks']['leads'] = true;
$r = PlannerModel::drag($base, $s, 'cpl', 400)['result'];
$assert($near($r['values']['leads'], 200) && $near($r['values']['ads'], 80000), 'cheaper lead with leads locked: ads fall');
$s['locks']['ads'] = true;
$r = PlannerModel::drag($base, $s, 'cpl', 400);
$assert(!$r['ok'] && $near($r['result']['values']['cpl'], 500) && $r['note'] !== '', 'ads and leads locked: the price cannot move, with a note');

// ---- leads and ads
$r = PlannerModel::drag($base, $start, 'leads', 220)['result'];
$assert($near($r['values']['ads'], 110000), 'more leads at the same price: ads follow');
$s = $start;
$s['locks']['ads'] = true;
$s['locks']['cpl'] = false;
$r = PlannerModel::drag($base, $s, 'leads', 220)['result'];
$assert($near($r['values']['ads'], 100000) && $near($r['values']['cpl'], 454.55, 0.01), 'more leads with ads locked: the price falls');
$r = PlannerModel::drag($base, $start, 'ads', 120000)['result'];
$assert($near($r['values']['leads'], 240) && $near($r['values']['cpl'], 500), 'more ads: more leads');
$r = PlannerModel::drag($base, $start, 'fund:1', 120000)['result'];
$assert($near($r['values']['leads'], 240) && $near($fund($r, 1), 120000), 'the ads fund is the ads row');
$r = PlannerModel::drag($base, $start, 'clients_new', 110)['result'];
$assert($near($r['values']['leads'], 220) && $near($r['values']['ads'], 110000), 'new clients pull leads and ads');

// ---- load pulls visits, visits pull payroll and insurance
$r = PlannerModel::drag($base, $start, 'load_pct', 80);
$rr = $r['result'];
$k = $rr['values']['services'] / $ev['values']['services'];
$assert($r['ok'] && $near($rr['values']['load_pct'], 80, 0.05), 'load goes where it is pulled');
$assert($near($fund($rr, 2), 420000 * $k, 1) && $near($fund($rr, 3), 42000 * $k, 1) && $k > 1.1, 'doctors payroll and its insurance follow the load');
$assert($near($fund($rr, 4), 70000 * $rr['values']['visits'] / 700, 1), 'supplies follow visits');
$assert($near($fund($rr, 5), 200000) && $near($fund($rr, 6), 20000) && $near($fund($rr, 7), 150000), 'office payroll, its insurance and rent stay');
$assert($near($rr['values']['avg_check'], 2000) && $near($rr['values']['cpl'], 500), 'locked check and lead price stay');
$r = PlannerModel::drag($base, $start, 'fund:5', 240000)['result'];
$assert($near($fund($r, 6), 24000), 'office insurance follows office payroll');
$r = PlannerModel::drag($base, $start, 'avg_check', 2200)['result'];
$assert($near($fund($r, 2), 462000, 1) && $near($fund($r, 4), 70000), 'a higher check raises payroll but not supplies');
$r = PlannerModel::drag($base, $start, 'load_pct', 98);
$assert(!$r['ok'] && $r['result']['values']['load_pct'] <= 90.06 && $r['note'] !== '', 'load stops at the ceiling');

// ---- goals and locks
$s = $start;
foreach ($s['locks'] as $c => $on) {
    $s['locks'][$c] = true;
}
$r = PlannerModel::drag($base, $s, 'profit', $v['profit'] + 10000);
$assert(!$r['ok'] && $r['note'] !== '' && $near($r['result']['values']['profit'], $v['profit']), 'all locked: profit does not move');
$r = PlannerModel::drag($base, $start, 'owner', $v['owner'] * 1.2);
$assert($r['ok'] && $near($r['result']['values']['owner'], $v['owner'] * 1.2) && $near($r['result']['values']['profit'], $v['profit'], 200), 'payouts grow from cash, profit stays');
$assert($r['result']['values']['cash'] > $v['cash'], 'payouts need more cash');
$s = $start;
$s['locks']['profit'] = false;
$r = PlannerModel::drag($base, $s, 'owner', $v['owner'] + 10000)['result'];
$assert($near($r['values']['profit'], $v['profit'] - 10000 , 1) && $near($r['values']['cash'], $v['cash']), 'profit unlocked: payouts are taken from it');
$dear = $base;
$dear['cpl'] = 3000.0;
$s = PlannerBaseline::freshState($dear)['scenarios']['base'];
$s['locks'] = PlannerModel::presets()['leads']['locks'];
$was = PlannerModel::evaluate($dear, $s)['values'];
$r = PlannerModel::drag($dear, $s, 'profit', $was['profit'] + 10000);
$assert(!$r['ok'] && $near($r['result']['values']['leads'], $was['leads']) && str_contains($r['note'], '3000'), 'leads that do not pay back are not bought for profit');

// ---- every slider position is defined
$broken = [];
foreach (array_merge(array_keys($start['locks']), ['load_pct', 'cash', 'owner', 'visits', 'clients_rebook']) as $row) {
    foreach ([0, 0.5, 0.7, 1, 1.3, 5] as $f) {
        $r = PlannerModel::drag($base, $start, $row, (float)$v[$row] * $f)['result']['values'];
        if (!$near($r['ads'], $r['leads'] * $r['cpl'], 5) || !$near($r['clients_new'], $r['leads'] * $r['conversion'], 0.05) || in_array(false, array_map('is_finite', array_filter($r, 'is_float')), true)) {
            $broken[] = "$row×$f";
        }
    }
}
$assert($broken === [], 'the equations hold after every move' . ($broken ? ': ' . implode(', ', $broken) : ''));

// ---- a typed value may leave the slider corridor; the causes follow
$r = PlannerModel::drag($base, $start, 'leads', 500);
$assert($near($r['result']['values']['leads'], 500) && $near($r['result']['values']['ads'], 250000), 'typed leads beyond the slider: ads follow');
// Profit slider ends near 394 000; 450 000 is past it and still under the load ceiling.
$r = PlannerModel::drag($base, $start, 'profit', 450000);
$assert($r['ok'] && $near($r['result']['values']['profit'], 450000, 2), 'typed profit past the slider is reached');
$assert($r['result']['values']['profit'] > $v['profit'] * 1.3, 'the reached profit sits past the old slider end');
$r = PlannerModel::drag($base, $start, 'conversion', 1.4);
$assert($near($r['result']['values']['conversion'], 1), 'a share still stops at 100%');

echo $fail === 0 ? "ALL OK\n" : "FAILED {$fail}\n";
exit($fail === 0 ? 0 : 1);
