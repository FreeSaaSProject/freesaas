<?php
declare(strict_types=1);
/** @var int $year */
/** @var list<int> $years */
/** @var int $yStart */
/** @var int $yEnd */
/** @var array<int,string> $periodLabels */
/** @var array<int,int> $periodYears */
/** @var list<array{id:int,name:string,revenue:float,direct:float,allocated:float,contribution:float}> $summary */
/** @var array<string,array<int,float|string>> $revenue */
/** @var array<string,array<int,float|string>> $contribution */
/** @var bool $showZeros */
/** @var bool $empty */
/** @var int|null $branchId */
/** @var array<string,mixed> $meta */
/** @var int $rangeFrom */
/** @var int $rangeTo */
/** @var string $sort */
/** @var string $dir */
/** @var string $listPath */
/** @var array<string,mixed> $listFilters */

$branchId = isset($branchId) && $branchId !== null ? (int)$branchId : null;
$summary = isset($summary) && is_array($summary) ? $summary : [];
$revenue = isset($revenue) && is_array($revenue) ? $revenue : [];
$contribution = isset($contribution) && is_array($contribution) ? $contribution : [];
$meta = isset($meta) && is_array($meta) ? $meta : [];
$payrollMeta = is_array($meta['payroll'] ?? null) ? $meta['payroll'] : [];
$rangeFrom = (int)($rangeFrom ?? ($meta['range_from'] ?? 0));
$rangeTo = (int)($rangeTo ?? ($meta['range_to'] ?? 0));
$sort = (string)($sort ?? 'contribution');
$dir = ((string)($dir ?? 'desc')) === 'asc' ? 'asc' : 'desc';
$listPath = (string)($listPath ?? '/finance/directions');
$listFilters = isset($listFilters) && is_array($listFilters) ? $listFilters : [];
$periodLabels = $periodLabels ?? [];
$cols = array_keys($periodLabels);

$drillHref = static function (string $line) use ($rangeFrom, $rangeTo, $branchId): string {
    $q = [
        'mode' => 'accrual',
        'line' => $line,
        'from' => $rangeFrom,
        'to' => $rangeTo,
    ];
    if ($branchId !== null && $branchId > 0) {
        $q['branch_id'] = $branchId;
    }
    return '/finance/opiu/drill?' . http_build_query($q);
};

$qsBase = static function (array $extra = []) use ($year, $showZeros, $branchId, $sort, $dir): string {
    $q = [];
    if ($branchId !== null && !array_key_exists('branch_id', $extra)) {
        $q['branch_id'] = $branchId;
    }
    if ($year > 0) {
        $q['year'] = $year;
    }
    if ($showZeros) {
        $q['show_zeros'] = 1;
    }
    if (!array_key_exists('sort', $extra)) {
        $q['sort'] = $sort;
    }
    if (!array_key_exists('dir', $extra)) {
        $q['dir'] = $dir;
    }
    foreach ($extra as $k => $v) {
        if ($v === null || $v === '' || $v === 0 || $v === false) {
            unset($q[$k]);
            continue;
        }
        $q[$k] = $v;
    }
    if ($q === []) {
        return '/finance/directions';
    }
    return '/finance/directions?' . http_build_query($q);
};

$fmt = static function ($v): string {
    return number_format((float)$v, 2, '.', ' ');
};
$fmtPct = static function (?float $v): string {
    if ($v === null) {
        return '—';
    }
    return number_format($v, 1, '.', ' ') . '%';
};

$summaryVisible = [];
$totalContrib = 0.0;
$totalRev = 0.0;
foreach ($summary as $row) {
    if (
        !$showZeros
        && (float)($row['revenue'] ?? 0) == 0.0
        && (float)($row['direct'] ?? 0) == 0.0
        && (float)($row['allocated'] ?? 0) == 0.0
        && (float)($row['contribution'] ?? 0) == 0.0
    ) {
        continue;
    }
    $summaryVisible[] = $row;
    $totalContrib += (float)($row['contribution'] ?? 0);
    $totalRev += (float)($row['revenue'] ?? 0);
}

$renderPeriodMatrix = static function (
    array $matrix,
    array $cols,
    bool $showZeros,
    string $prefix
) use ($fmt): void {
    if ($matrix === []) {
        return;
    }
    $first = true;
    $rowN = 1;
    $zebra = false;
    foreach ($matrix as $rowKey => $row) {
        if ($first) {
            $first = false;
            continue;
        }
        $label = (string)($row[0] ?? $rowKey);
        $hasNonZero = false;
        foreach ($cols as $n) {
            $v = $row[$n] ?? 0;
            if (is_numeric($v) && (float)$v != 0.0) {
                $hasNonZero = true;
                break;
            }
        }
        if (!$hasNonZero && !$showZeros) {
            continue;
        }
        $trClass = $zebra ? ' class="zebra"' : '';
        $zebra = !$zebra;
        echo '<tr' . $trClass . '>';
        echo '<td class="rownum">' . e($prefix . $rowN) . '</td>';
        echo '<td class="sticky-label">' . e($label) . '</td>';
        $sum = 0.0;
        foreach ($cols as $n) {
            $v = $row[$n] ?? 0;
            $sum += (float)$v;
            echo '<td class="num">' . e($fmt($v)) . '</td>';
        }
        echo '<td class="num"><b>' . e($fmt($sum)) . '</b></td>';
        echo '</tr>';
        $rowN++;
    }
};

$prevYear = $year > 0 ? $year - 1 : 0;
$nextYear = $year > 0 ? $year + 1 : 0;
$colCount = 2 + count($cols) + 1;
?>
<section class="page-head finance-page">
  <div class="page-head-row">
    <div>
      <h1><?= te('finance.directions.title') ?></h1>
      <p class="muted"><?= te('finance.directions.hint') ?></p>
    </div>
    <div class="page-actions">
      <a class="btn-secondary" href="<?= e($qsBase(['export' => 'xlsx'])) ?>"><?= te('finance.directions.export_xlsx') ?></a>
      <?php if (class_exists('ModuleManager', false) && ModuleManager::isEnabled('abcd') && Auth::can('abcd.view')): ?>
        <a class="btn-secondary" href="/abcd/reconcile?year=<?= (int)($year > 0 ? $year : date('Y')) ?>"><?= te('finance.directions.link_abcd_reconcile') ?></a>
      <?php endif; ?>
    </div>
  </div>
</section>

<nav class="finance-nav" aria-label="<?= te('finance.balance.nav_aria') ?>">
  <a href="/finance/balance"><?= te('finance.menu.balance') ?></a>
  <span class="sep">|</span>
  <?php if ($year > 0): ?>
    <?php if ($prevYear >= $yStart): ?>
      <a href="<?= e($qsBase(['year' => $prevYear])) ?>">[<?= (int)$prevYear ?>]</a>
    <?php endif; ?>
    <a href="<?= e($qsBase(['year' => null])) ?>">[<?= te('finance.balance.nav_all') ?>]</a>
    <?php if ($nextYear <= $yEnd): ?>
      <a href="<?= e($qsBase(['year' => $nextYear])) ?>">[<?= (int)$nextYear ?>]</a>
    <?php endif; ?>
    <span class="sep">|</span>
    <span><?= te('finance.balance.year') ?>: <b><?= (int)$year ?></b></span>
  <?php else: ?>
    <span><?= te('finance.balance.year_all') ?></span>
    <?php if ($years !== []): ?>
      <span class="sep">|</span>
      <?php foreach ($years as $yy): ?>
        <a href="<?= e($qsBase(['year' => (int)$yy])) ?>">[<?= (int)$yy ?>]</a>
      <?php endforeach; ?>
    <?php endif; ?>
  <?php endif; ?>
  <?php if (class_exists('BranchContext', false) && BranchContext::isActive() && BranchContext::canViewAll()): ?>
    <span class="sep">|</span>
    <form class="finance-yoy-form" method="get" action="/finance/directions" style="display:inline-flex;align-items:center;gap:0.35rem">
      <?php if ($year > 0): ?><input type="hidden" name="year" value="<?= (int)$year ?>"><?php endif; ?>
      <?php if ($showZeros): ?><input type="hidden" name="show_zeros" value="1"><?php endif; ?>
      <?= ListQuery::sortHiddenInputs($sort, $dir) ?>
      <label><?= te('branches.field.branch') ?>:
        <select name="branch_id" onchange="this.form.submit()">
          <option value=""<?= $branchId === null ? ' selected' : '' ?>><?= te('branches.field.filter_all') ?></option>
          <option value="0"<?= $branchId === 0 ? ' selected' : '' ?>><?= te('branches.switcher.shared') ?></option>
          <?php foreach (BranchContext::pickerOptions(false) as $bid => $blabel): ?>
            <option value="<?= (int)$bid ?>"<?= $branchId === (int)$bid ? ' selected' : '' ?>><?= e($blabel) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </form>
  <?php endif; ?>
  <span class="sep">|</span>
  <?php if ($showZeros): ?>
    <a href="<?= e($qsBase(['show_zeros' => null])) ?>"><?= te('finance.balance.hide_zeros') ?></a>
  <?php else: ?>
    <a href="<?= e($qsBase(['show_zeros' => 1])) ?>"><?= te('finance.balance.show_zeros') ?></a>
  <?php endif; ?>
</nav>

<?php if ($empty): ?>
  <p class="muted"><?= te('finance.balance.empty') ?></p>
<?php else: ?>

<div class="finance-scroll">
<table class="finance-report">
<thead>
<tr>
  <th class="rownum">#</th>
  <?= ListQuery::sortTh(t('finance.opiu.direction_axis'), 'name', $sort, $dir, $listPath, $listFilters) ?>
  <?= ListQuery::sortTh(t('finance.opiu.revenue'), 'revenue', $sort, $dir, $listPath, $listFilters) ?>
  <?= ListQuery::sortTh(t('finance.opiu.direction_direct'), 'direct', $sort, $dir, $listPath, $listFilters) ?>
  <?= ListQuery::sortTh(t('finance.directions.col.materials'), 'direct_materials', $sort, $dir, $listPath, $listFilters) ?>
  <?= ListQuery::sortTh(t('finance.opiu.direction_allocated'), 'allocated', $sort, $dir, $listPath, $listFilters) ?>
  <?= ListQuery::sortTh(t('finance.opiu.direction_contribution'), 'contribution', $sort, $dir, $listPath, $listFilters) ?>
  <?= ListQuery::sortTh(t('finance.directions.col.margin'), 'margin', $sort, $dir, $listPath, $listFilters) ?>
  <?= ListQuery::sortTh(t('finance.directions.col.share'), 'share', $sort, $dir, $listPath, $listFilters) ?>
</tr>
</thead>
<tbody>
  <tr class="section-title">
    <td class="rownum"></td>
    <td class="sticky-label" colspan="8"><?= te('finance.directions.section.summary') ?></td>
  </tr>
  <?php
  $sn = 1;
  $zebra = false;
  foreach ($summaryVisible as $row):
      $dirId = (int)($row['id'] ?? 0);
      $detailId = 'finance-dir-detail-' . $dirId . '-' . $sn;
      $trClass = $zebra ? ' class="zebra finance-dir-row"' : ' class="finance-dir-row"';
      $zebra = !$zebra;
      $canDrill = $rangeFrom > 0 && $rangeTo > $rangeFrom;
      $rev = (float)($row['revenue'] ?? 0);
      $contrib = (float)($row['contribution'] ?? 0);
      $dps = (float)($row['direct_dps'] ?? 0);
      $accrued = (float)($row['direct_accrued'] ?? 0);
      $burden = (float)($row['direct_burden'] ?? 0);
      $materials = (float)($row['direct_materials'] ?? 0);
      $alloc = (float)($row['allocated'] ?? 0);
      $marginPct = array_key_exists('margin', $row) && $row['margin'] !== null
          ? (float)$row['margin']
          : (abs($rev) > 0.00001 ? ($contrib / $rev) * 100.0 : null);
      $sharePct = array_key_exists('share', $row) && $row['share'] !== null
          ? (float)$row['share']
          : (abs($totalContrib) > 0.00001 ? ($contrib / $totalContrib) * 100.0 : null);
      ?>
  <tr<?= $trClass ?>>
    <td class="rownum">
      <button type="button" class="finance-dir-toggle" aria-expanded="false"
              aria-controls="<?= e($detailId) ?>" data-finance-dir-toggle
              title="<?= te('finance.directions.expand') ?>">▸</button>
      <?= te('finance.row.direction') ?><?= (int)$sn ?>
    </td>
    <td class="sticky-label"><?= e((string)$row['name']) ?></td>
    <td class="num"><?= e($fmt($rev)) ?></td>
    <td class="num"><?= e($fmt($row['direct'])) ?></td>
    <td class="num"><?= e($fmt($materials)) ?></td>
    <td class="num"><?= e($fmt($alloc)) ?></td>
    <td class="num"><b><?= e($fmt($contrib)) ?></b></td>
    <td class="num muted"><?= e($fmtPct($marginPct)) ?></td>
    <td class="num muted"><?= e($fmtPct($sharePct)) ?></td>
  </tr>
  <tr id="<?= e($detailId) ?>" class="finance-dir-detail" hidden>
    <td class="rownum"></td>
    <td class="sticky-label" colspan="8">
      <?php
      $pctOfRev = static function (float $amount) use ($rev): ?float {
          return abs($rev) > 0.00001 ? ($amount / $rev) * 100.0 : null;
      };
      ?>
      <table class="finance-dir-breakdown">
        <thead>
        <tr>
          <th></th>
          <th class="num"><?= te('finance.directions.break.amount') ?></th>
          <th class="num" title="<?= te('finance.directions.col.margin_hint') ?>"><?= te('finance.directions.break.of_revenue') ?></th>
        </tr>
        </thead>
        <tbody>
        <tr>
          <td><?= te('finance.directions.break.revenue') ?></td>
          <td class="num">
            <?php if ($canDrill && $dirId > 0 && $rev != 0.0): ?>
              <a class="cell-link" data-opiu-drill
                 data-opiu-drill-label="<?= e((string)$row['name'] . ' — ' . t('finance.directions.break.revenue')) ?>"
                 href="<?= e($drillHref('dir_rev_' . $dirId)) ?>"><?= e($fmt($rev)) ?></a>
            <?php else: ?>
              <?= e($fmt($rev)) ?>
            <?php endif; ?>
          </td>
          <td class="num muted"><?= e($fmtPct($pctOfRev($rev))) ?></td>
        </tr>
        <tr>
          <td><?= te('finance.directions.break.accrued') ?></td>
          <td class="num"><?= e($fmt($accrued)) ?></td>
          <td class="num muted"><?= e($fmtPct($pctOfRev($accrued))) ?></td>
        </tr>
        <tr>
          <td><?= te('finance.directions.break.burden') ?></td>
          <td class="num"><?= e($fmt($burden)) ?></td>
          <td class="num muted"><?= e($fmtPct($pctOfRev($burden))) ?></td>
        </tr>
        <tr>
          <td><?= te('finance.directions.break.materials') ?></td>
          <td class="num"><?= e($fmt($materials)) ?></td>
          <td class="num muted"><?= e($fmtPct($pctOfRev($materials))) ?></td>
        </tr>
        <tr>
          <td><?= te('finance.directions.break.dps') ?></td>
          <td class="num">
            <?php if ($canDrill && $dps != 0.0): ?>
              <a class="cell-link" data-opiu-drill
                 data-opiu-drill-label="<?= e((string)$row['name'] . ' — ' . t('finance.directions.break.dps')) ?>"
                 href="<?= e($drillHref('dir_dps_' . $dirId)) ?>"><?= e($fmt($dps)) ?></a>
            <?php else: ?>
              <?= e($fmt($dps)) ?>
            <?php endif; ?>
          </td>
          <td class="num muted"><?= e($fmtPct($pctOfRev($dps))) ?></td>
        </tr>
        <tr>
          <td><?= te('finance.directions.break.allocated') ?></td>
          <td class="num"><?= e($fmt($alloc)) ?></td>
          <td class="num muted"><?= e($fmtPct($pctOfRev($alloc))) ?></td>
        </tr>
        <tr>
          <td><b><?= te('finance.opiu.direction_contribution') ?></b></td>
          <td class="num"><b><?= e($fmt($contrib)) ?></b></td>
          <td class="num muted"><b><?= e($fmtPct($marginPct)) ?></b></td>
        </tr>
        <tr>
          <td><?= te('finance.directions.col.share') ?></td>
          <td class="num muted" colspan="2"><?= e($fmtPct($sharePct)) ?> <?= te('finance.directions.break.of_total_contrib') ?></td>
        </tr>
        </tbody>
      </table>
      <p class="muted finance-dir-break-hint"><?= te('finance.directions.break.hint') ?></p>
    </td>
  </tr>
  <?php
      $sn++;
  endforeach;
  if ($summaryVisible !== []):
  ?>
  <tr class="finance-dir-total">
    <td class="rownum"></td>
    <td class="sticky-label"><b><?= te('finance.odds.sum') ?></b></td>
    <td class="num"><b><?= e($fmt($totalRev)) ?></b></td>
    <td class="num"></td>
    <td class="num"></td>
    <td class="num"></td>
    <td class="num"><b><?= e($fmt($totalContrib)) ?></b></td>
    <td class="num muted"><?= e($fmtPct(abs($totalRev) > 0.00001 ? ($totalContrib / $totalRev) * 100.0 : null)) ?></td>
    <td class="num muted"><?= e($fmtPct($summaryVisible !== [] ? 100.0 : null)) ?></td>
  </tr>
  <?php endif; ?>
</tbody>
</table>
</div>

<div class="finance-scroll">
<table class="finance-report">
<thead>
<tr>
  <th class="rownum">#</th>
  <th class="sticky-label"><?= te('finance.opiu.direction_axis') ?></th>
  <?php foreach ($cols as $n): ?>
    <?php $label = (string)($periodLabels[$n] ?? ''); ?>
    <th class="num">
      <?php if ($year === 0 && isset($periodYears[$n])): ?>
        <a class="finance-period-link" href="<?= e($qsBase(['year' => (int)$periodYears[$n]])) ?>"><?= e($label) ?></a>
      <?php else: ?>
        <?= e($label) ?>
      <?php endif; ?>
    </th>
  <?php endforeach; ?>
  <th class="num"><?= te('finance.odds.sum') ?></th>
</tr>
</thead>
<tbody>
  <tr class="section-title">
    <td class="rownum"></td>
    <td class="sticky-label" colspan="<?= (int)($colCount - 1) ?>"><?= te('finance.directions.section.revenue_periods') ?></td>
  </tr>
  <?php $renderPeriodMatrix($revenue, $cols, $showZeros, t('finance.row.revenue')); ?>
  <tr class="section-title">
    <td class="rownum"></td>
    <td class="sticky-label" colspan="<?= (int)($colCount - 1) ?>"><?= te('finance.directions.section.contribution_periods') ?></td>
  </tr>
  <?php $renderPeriodMatrix($contribution, $cols, $showZeros, t('finance.row.contribution')); ?>
</tbody>
</table>
</div>
<p class="muted"><?= te('finance.opiu.direction_hint') ?></p>
<?php if (!empty($payrollMeta['enabled'])): ?>
<p class="muted"><?= te('finance.opiu.payroll_gap', [
    'gap' => $fmt($payrollMeta['gap'] ?? 0),
    'fot' => $fmt($payrollMeta['cash_fot'] ?? 0),
    'tax' => $fmt($payrollMeta['cash_tax'] ?? 0),
]) ?></p>
<?php endif; ?>
<?php endif; ?>
