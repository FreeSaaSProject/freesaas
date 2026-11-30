<?php
declare(strict_types=1);
/**
 * The plan/fact matrix shared by the year, month and week scales of /budget: rows in the sheet order, a column
 * per period, fact over plan in every cell.
 *
 * @var array{
 *   columns:list<array{key:string,label:string,state:string,anchor?:string,href?:string,title?:string,from?:string,to?:string,aside?:array{href:string,label:string},badge?:array{href:string,label:string,status:string,title?:string}}>,
 *   sheet:list<array<string,mixed>>,
 *   total_label:?string,
 *   detail:bool,
 *   deviation:bool,
 *   meta:list<array{label:string,cells:list<string>,total:string}>,
 *   footer:?list<string>,
 *   total_from?:string,
 *   total_to?:string
 * } $matrix
 */
$columns = $matrix['columns'];
$sheet = $matrix['sheet'];
$totalLabel = $matrix['total_label'];
$detail = !empty($matrix['detail']);
$deviation = !empty($matrix['deviation']);
$meta = $matrix['meta'] ?? [];
$footer = $matrix['footer'] ?? null;
// Period of the total column: the fact in it links to the DPS of that range.
$totalFrom = (string)($matrix['total_from'] ?? '');
$totalTo = (string)($matrix['total_to'] ?? '');

$money = static function ($n): string {
    return number_format((float)$n, 0, '.', ' ');
};
$signed = static function (float $n, int $dec = 0): string {
    $s = number_format(abs($n), $dec, '.', ' ');
    if ($dec > 0) {
        $s = rtrim(rtrim($s, '0'), '.');
    }
    return ($n > 0.0001 ? '+' : ($n < -0.0001 ? '−' : '')) . $s;
};
$pct = static function ($n): string {
    return rtrim(rtrim(number_format((float)$n, 1, '.', ''), '0'), '.') . '%';
};
/** «123 000 (24.5%)» for a money amount and its share of the period's revenue. */
$both = static function ($amount, $share) use ($money, $pct): string {
    if ($amount === null) {
        return '—';
    }
    return $money($amount) . ($share !== null ? ' (' . $pct($share) . ')' : '');
};
/**
 * One cell: fact over plan. Revenue rows show money, every other row the share of the period's revenue
 * (and, in detail mode, the money next to it). Green/red: fact within plan.
 */
$cell = static function (?array $c, string $bandKind, bool $isMoney, string $extra = '', string $factHref = '') use ($money, $pct, $both, $detail): string {
    if ($c === null) {
        return '<td class="num muted bud-hcell' . $extra . '">—</td>';
    }
    $fact = $c['fact'] ?? null;
    $planTxt = $isMoney ? $money($c['plan']) : $pct($c['plan_pct']);
    $planMoney = !$isMoney && $detail ? '<span class="bud-hmoney">' . e($money($c['plan'])) . '</span>' : '';
    if ($fact === null) {
        $factTxt = '—';
        $factMoney = '';
        $cls = '';
    } else {
        $factTxt = $isMoney ? $money($fact) : (($c['fact_pct'] ?? null) !== null ? $pct($c['fact_pct']) : '—');
        $factMoney = !$isMoney && $detail ? '<span class="bud-hmoney">' . e($money($fact)) . '</span>' : '';
        $ok = BudgetSheet::inBand((float)$c['plan'], (float)$fact, $bandKind);
        $cls = $ok === null ? '' : ($ok ? ' bud-band-ok' : ' bud-band-bad');
    }
    $tip = t('budget.history.tip', [
        'fact' => $isMoney ? ($fact === null ? '—' : $money($fact)) : $both($fact, $c['fact_pct'] ?? null),
        'plan' => $isMoney ? $money($c['plan']) : $both($c['plan'], $c['plan_pct']),
    ]);
    // The fact opens the DPS it is made of.
    $factInner = $factHref !== '' && $fact !== null
        ? '<a href="' . e($factHref) . '" title="' . te('budget.fact_link.open') . '">' . e($factTxt) . '</a>'
        : e($factTxt);
    return '<td class="num bud-hcell' . $extra . '" title="' . e($tip) . '">'
        . '<span class="bud-pct bud-hfact' . $cls . '">' . $factInner . $factMoney . '</span>'
        . '<span class="bud-hplan muted">' . e($planTxt) . $planMoney . '</span></td>';
};
/** Deviation fact − plan on the fact line: money and, for share rows, percentage points. */
$dev = static function (?array $c, string $bandKind, bool $isMoney) use ($signed): string {
    if ($c === null || ($c['fact'] ?? null) === null) {
        return '<td class="num muted bud-hcell bud-hdev bud-sep">—</td>';
    }
    $d = (float)$c['fact'] - (float)$c['plan'];
    $txt = $signed($d);
    if (!$isMoney && ($c['fact_pct'] ?? null) !== null) {
        $txt .= ' (' . $signed((float)$c['fact_pct'] - (float)$c['plan_pct'], 1) . '%)';
    }
    $ok = BudgetSheet::inBand((float)$c['plan'], (float)$c['fact'], $bandKind);
    $cls = $ok === null ? '' : ($ok ? ' bud-band-ok' : ' bud-band-bad');
    return '<td class="num bud-hcell bud-hdev bud-sep"><span class="bud-pct bud-hfact' . $cls . '">' . e($txt) . '</span>'
        . '<span class="bud-hplan">&nbsp;</span></td>';
};
$labels = '<td class="bud-hname-pair bud-hlabels">'
    . '<span title="' . te('budget.history.fact_hint') . '">' . te('budget.history.fact_short') . '</span>'
    . '<span class="muted" title="' . te('budget.history.plan_hint') . '">' . te('budget.history.plan_short') . '</span></td>';
$tail = ($totalLabel !== null ? 1 : 0) + ($deviation ? 1 : 0);
$span = count($columns) + 2 + $tail;
?>
<div class="table-wrap bud-sheet">
  <table class="data bud-history-table">
    <thead>
      <tr>
        <th class="bud-hname"><?= te('budget.sheet.col.article') ?></th>
        <th class="bud-hname-pair bud-hlabels">
          <span title="<?= te('budget.history.fact_hint') ?>"><?= te('budget.history.fact_short') ?></span>
          <span class="muted" title="<?= te('budget.history.plan_hint') ?>"><?= te('budget.history.plan_short') ?></span>
        </th>
        <?php foreach ($columns as $col):
            $state = (string)$col['state'];
            $cur = $state === 'current'; ?>
          <th class="num<?= $cur ? ' bud-hcur' : '' ?>"<?= !empty($col['anchor']) ? ' id="' . e((string)$col['anchor']) . '"' : '' ?>>
            <?php if (!empty($col['href'])): ?>
              <a href="<?= e((string)$col['href']) ?>" title="<?= e((string)($col['title'] ?? '')) ?>"><?= e((string)$col['label']) ?></a>
            <?php else: ?>
              <?= e((string)$col['label']) ?>
            <?php endif; ?>
            <?php if (!empty($col['aside']['href'])): ?>
              <a class="btn-secondary bud-hweeks" href="<?= e((string)$col['aside']['href']) ?>"><?= e((string)$col['aside']['label']) ?></a>
            <?php endif; ?>
            <?php if (!empty($col['badge']['href'])): ?>
              <a class="bud-income-badge bud-income-badge-<?= e((string)$col['badge']['status']) ?>" href="<?= e((string)$col['badge']['href']) ?>" title="<?= e((string)($col['badge']['title'] ?? '')) ?>"><?= e((string)$col['badge']['label']) ?></a>
            <?php endif; ?>
            <span class="bud-hstate muted"><?= te('budget.history.state.' . $state) ?><?= $state === 'past' ? ' 🔒' : '' ?></span>
          </th>
        <?php endforeach; ?>
        <?php if ($totalLabel !== null): ?><th class="num bud-sep bud-htotal"><?= e($totalLabel) ?></th><?php endif; ?>
        <?php if ($deviation): ?><th class="num bud-sep"><?= te('budget.sheet.col.delta') ?></th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($sheet as $r):
        $type = (string)$r['type'];
        if ($type === 'section'): ?>
      <tr class="bud-row-section">
        <td class="bud-hname"><?= e((string)$r['label']) ?></td>
        <td class="bud-hname-pair bud-hlabels"></td>
        <td colspan="<?= $span - 2 ?>"></td>
      </tr>
    <?php continue; endif;
        $isMoney = !empty($r['money']);
        $band = (string)$r['band'];
        $cls = $type === 'article' ? '' : 'bud-row-' . (string)$r['key'] . ' bud-row-' . $type . ' bud-row-bold';
        $rowIds = array_map('intval', (array)($r['article_ids'] ?? [])); ?>
      <tr<?= $cls !== '' ? ' class="' . e($cls) . '"' : '' ?>>
        <td class="bud-hname"><?= e((string)$r['label']) ?></td>
        <?= $labels ?>
        <?php foreach ($columns as $i => $col): ?>
          <?= $cell($r['cells'][$i] ?? null, $band, $isMoney, '', (string)($r['cells'][$i]['href'] ?? '') ?: BudgetFactLinks::sheetCell($type, $rowIds, (string)($col['from'] ?? ''), (string)($col['to'] ?? ''))) ?>
        <?php endforeach; ?>
        <?php if ($totalLabel !== null): ?><?= $cell($r['year'] ?? null, $band, $isMoney, ' bud-sep bud-htotal', (string)($r['year']['href'] ?? '') ?: BudgetFactLinks::sheetCell($type, $rowIds, $totalFrom, $totalTo)) ?><?php endif; ?>
        <?php if ($deviation): ?>
          <?= $dev($totalLabel !== null ? ($r['year'] ?? null) : ($r['cells'][0] ?? null), $band, $isMoney) ?>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    <?php foreach ($meta as $m): ?>
      <tr class="bud-row-meta">
        <td class="bud-hname"><?= e($m['label']) ?></td>
        <td class="bud-hname-pair bud-hlabels"></td>
        <?php foreach ($m['cells'] as $html): ?><td class="num"><?= $html ?></td><?php endforeach; ?>
        <?php if ($totalLabel !== null): ?><td class="num bud-sep"><?= $m['total'] ?></td><?php endif; ?>
        <?php if ($deviation): ?><td class="bud-sep"></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <?php if ($footer !== null): ?>
    <tfoot>
      <tr>
        <td colspan="2"></td>
        <?php foreach ($footer as $html): ?><td class="num bud-hbtn"><?= $html ?></td><?php endforeach; ?>
        <?php if ($tail > 0): ?><td class="bud-sep" colspan="<?= $tail ?>"></td><?php endif; ?>
      </tr>
    </tfoot>
    <?php endif; ?>
  </table>
</div>
