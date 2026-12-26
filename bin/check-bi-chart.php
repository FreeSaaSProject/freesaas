#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Quick charts (BiChart): numbers against plain SQL, default filters, access, storage with an assistant answer.
 * Accounting is only read; the test chat is written inside a transaction that is rolled back.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!ModuleManager::isEnabled('bi') || !ModuleManager::isEnabled('ledger')) {
    echo "SKIP bi or ledger disabled\n";
    exit(0);
}
$failed = 0;
$ok = static function (bool $c, string $m) use (&$failed): void {
    echo ($c ? 'OK   ' : 'FAIL ') . $m . "\n";
    $failed += $c ? 0 : 1;
};
$error = static function (array $in): string {
    try {
        BiChart::build($in);
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }

    return '';
};
$pdo = Database::pdo();
$uid = (int)$pdo->query("SELECT id FROM base_users WHERE enabled = '1' ORDER BY id LIMIT 1")->fetchColumn();
$pdo->beginTransaction();
try {
    Auth::runAs($uid, static function () use ($pdo, $ok, $error): void {
        // Read only: base_account_moves may be MyISAM, where a rollback does not remove test rows.
        $last = (int)$pdo->query('SELECT MAX(DT) FROM base_account_moves WHERE DELETED = 0 AND UNCONFIRMED = 0 AND ID_MOVEMENT_LINKED = 0 AND DT < UNIX_TIMESTAMP()')->fetchColumn();
        $from = date('Y-m-01', (int)strtotime(date('Y-m-01', $last ?: time()) . ' -4 months'));
        $to = date('Y-m-t', $last ?: time());
        $base = ['title' => 't', 'chart_type' => 'bar', 'dataset' => 'account_moves', 'value' => 'summ', 'date_from' => $from, 'date_to' => $to];
        $range = ' DT BETWEEN ' . strtotime($from . ' 00:00:00') . ' AND ' . strtotime($to . ' 23:59:59');
        $sum = static fn (string $w): float => (float)$pdo->query("SELECT COALESCE(SUM(SUMM), 0) FROM base_account_moves WHERE {$w} AND DELETED = 0 AND UNCONFIRMED = 0 AND{$range}")->fetchColumn();
        $same = static fn (float $a, float $b): bool => abs($a - $b) < 0.05;
        $total = static fn (array $c): float => array_sum(array_column($c['data']['totals'] ?? [], 'sum'));

        if ($last > 0) {
            $c = BiChart::build($base + ['x' => 'month', 'split' => 'direction']);
            $months = array_map(static fn (int $i): string => date('m.Y', (int)strtotime("{$from} +{$i} months")), range(0, 4));
            $ok($c['section']['labels'] === $months, 'every month of the asked range is on the axis');
            $byDir = $c['data']['totals'];
            $ok($same((float)($byDir[t('ledger.bi.income')]['sum'] ?? 0), $sum('DIRECTION = 1 AND ID_MOVEMENT_LINKED = 0'))
                && $same((float)($byDir[t('ledger.bi.expense')]['sum'] ?? 0), $sum('DIRECTION = -1 AND ID_MOVEMENT_LINKED = 0')), 'income and expenses equal plain SQL without transfers');
            $c = BiChart::build($base + ['x' => 'month', 'where' => [['field' => 'linked_id', 'op' => '>', 'value' => 0]]]);
            $ok($same($total($c), $sum('ID_MOVEMENT_LINKED > 0')), 'a condition of the caller replaces the default one');
            foreach (['day', 'week', 'quarter', 'year'] as $x) {
                $ok($same($total(BiChart::build($base + ['x' => $x])), $sum('ID_MOVEMENT_LINKED = 0')), "step {$x}: nothing lost");
            }
            $c = BiChart::build($base + ['x' => 'account_move_types.name', 'limit' => 2]);
            $ok($same($total($c), $sum('ID_MOVEMENT_LINKED = 0')) && count($c['section']['labels']) <= 3, 'top N, the rest is summed');
        }
        $ok(strpos($error(['x' => 'month', 'value' => 'nope'] + $base), 'account_moves') !== false, 'an unknown field answers with the list of fields');
        $ok($error(['dataset' => 'base_users', 'x' => 'month'] + $base) !== '' && $error(['x' => 'SUMM) --'] + $base) !== '', 'tables and expressions are not accepted');
        $ok($error(['title' => 't', 'chart_type' => 'bar', 'labels' => ['a', 'b'], 'series' => [['name' => 'n', 'values' => [1]]]]) !== '', 'labels and values must match');

        $c = BiChart::build(['title' => '<i>', 'chart_type' => 'line', 'labels' => ['</script><b>', 'b'], 'series' => [['name' => 'n', 'values' => [1, null]]]]);
        $r = BiChart::onBlock(['block' => ['kind' => BiChart::BLOCK, 'data' => $c['section']], 'html' => '']);
        $ok($c['section']['datasets'][0]['data'] === [1.0, null] && strpos($r['html'], '<b>') === false && strpos($r['html'], '<i>') === false, 'a gap stays a gap, names cannot carry markup');

        if (ModuleManager::isEnabled('assistant') && class_exists('AssistantChats', false) && AssistantChats::enabled()) {
            $s = AssistantChats::store();
            $id = $s->createChat('chart');
            $s->addMessage($id, 'user', 'q');
            $s->addMessage($id, 'assistant', 'a', '', null, [], [['kind' => BiChart::BLOCK, 'data' => $c['section'], 'args' => ['x' => 'month']]]);
            $ui = AssistantChats::uiHistory($id);
            $ok(strpos($ui[1]['blocks'][0]['html'] ?? '', 'bi-chart-data') !== false && $ui[1]['blocks'][0]['assets'] !== [], 'a chart is kept with the answer');
            $ok(strpos(AssistantDialog::blocksForModel(AssistantChats::history($id)), '"x":"month"') !== false, 'the model knows how the chart was made');
        }
    });
} finally {
    $pdo->rollBack();
}
echo $failed === 0 ? "All checks passed\n" : "{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
