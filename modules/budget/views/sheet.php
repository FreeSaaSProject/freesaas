<?php
declare(strict_types=1);
/** @var string $mode year|month|weeks */
/** @var int $year */
/** @var string $periodYm */
/** @var bool $canEdit */
/** @var int $branchId */
/** @var list<array{id:int,name:string}> $branchOptions */
/** @var string $branchQs */
/** @var string $urlPrev */
/** @var string $urlNext */
/** @var string $urlThisMonth */
/** @var string $urlThisWeek */
/** @var array{html?:list<string>,data?:array<string,mixed>,meta?:list<array<string,mixed>>,totals?:list<array<string,mixed>>} $blocks */
/** @var array{type:string,message:string}|null $flash */
$canEdit = !empty($canEdit);
$pagerAttrs = ' data-pager-prev="' . e($urlPrev) . '" data-pager-next="' . e($urlNext) . '"';
$curYm = date('Y-m');
$blockHtml = (array)($blocks['html'] ?? []);
$blockTotals = (array)($blocks['totals'] ?? []);
$money = static function ($n): string {
    return number_format((float)$n, 0, '.', ' ');
};
/** Extension meta rows (budget.sheet.blocks) → matrix meta rows; a cell is keyed by column key or index. */
$blockMeta = static function (array $columns) use ($blocks, $money): array {
    $out = [];
    foreach ((array)($blocks['meta'] ?? []) as $m) {
        if (!is_array($m) || !isset($m['label'])) {
            continue;
        }
        $src = (array)($m['cells'] ?? []);
        $cells = [];
        foreach ($columns as $i => $col) {
            $v = $src[(string)$col['key']] ?? $src[$i] ?? '';
            $cells[] = is_int($v) || is_float($v) ? e($money($v)) : (string)$v;
        }
        $total = $m['total'] ?? '';
        $out[] = [
            'label' => (string)$m['label'],
            'cells' => $cells,
            'total' => is_int($total) || is_float($total) ? e($money($total)) : (string)$total,
        ];
    }
    return $out;
};
$totalsLine = static function () use ($blockTotals, $money): string {
    $parts = [];
    foreach ($blockTotals as $tt) {
        if (!is_array($tt) || !isset($tt['label'])) {
            continue;
        }
        $v = $tt['value'] ?? '';
        $parts[] = e((string)$tt['label']) . ': ' . e(is_int($v) || is_float($v) ? $money($v) : (string)$v);
    }
    return $parts === [] ? '' : ' · ' . implode(' · ', $parts);
};
/** Badge of a planned month whose target revenue has no matching income plan (BudgetIncomeLink); null = nothing to flag. */
$incomeBadge = static function (string $ym) use ($branchId): ?array {
    if (!BudgetIncomePlansRepository::ready()) {
        return null;
    }
    $chk = BudgetIncomeLink::check($ym, $branchId);
    if (!BudgetIncomeLink::isProblem($chk)) {
        return null;
    }
    return [
        'href' => (string)$chk['href'],
        'status' => (string)$chk['status'],
        'label' => $chk['status'] === BudgetIncomeLink::DIFF ? t('budget.income_link.badge_diff') : t('budget.income_link.badge_missing'),
        'title' => (string)$chk['text'],
    ];
};
?>
<?php if (!empty($flash['message'])): ?>
  <div class="flash flash-<?= e((string)$flash['type'] === 'ok' ? 'ok' : 'warn') ?>"><?= e((string)$flash['message']) ?></div>
<?php endif; ?>
<?php require __DIR__ . '/_notices.php'; ?>
<nav class="pager date-day-nav bud-history-nav" aria-label="<?= te($mode === 'year' ? 'budget.history.year_nav' : 'budget.sheet.month_nav') ?>"<?= $pagerAttrs ?>>
  <a class="btn-secondary" href="<?= e($urlPrev) ?>" title="<?= te($mode === 'year' ? 'budget.sheet.prev_year' : 'budget.sheet.prev_month') ?>">‹</a>
  <?php if ($mode === 'year'): ?>
    <form method="get" action="/budget" data-auto-filter>
      <?php if ($branchOptions !== []): ?><input type="hidden" name="branch" value="<?= e($branchId === BudgetBranch::ALL ? 'all' : (string)$branchId) ?>"><?php endif; ?>
      <label class="sr-only" for="budget-year"><?= te('budget.history.year') ?></label>
      <select id="budget-year" name="year" data-auto-submit>
        <?php foreach ($years as $y): ?>
          <option value="<?= (int)$y ?>"<?= (int)$y === $year ? ' selected' : '' ?>><?= (int)$y ?></option>
        <?php endforeach; ?>
        <?php if (!in_array($year, $years, true)): ?>
          <option value="<?= $year ?>" selected><?= $year ?></option>
        <?php endif; ?>
      </select>
    </form>
  <?php else: ?>
    <form class="bud-month-pick" method="get" action="/budget" data-auto-filter>
      <input type="hidden" name="mode" value="<?= e($mode) ?>">
      <?php if ($branchOptions !== []): ?><input type="hidden" name="branch" value="<?= e($branchId === BudgetBranch::ALL ? 'all' : (string)$branchId) ?>"><?php endif; ?>
      <label class="sr-only" for="budget-ym"><?= te('budget.sheet.pick_month') ?></label>
      <input id="budget-ym" type="month" name="ym" value="<?= e($periodYm) ?>">
    </form>
  <?php endif; ?>
  <a class="btn-secondary" href="<?= e($urlNext) ?>" title="<?= te($mode === 'year' ? 'budget.sheet.next_year' : 'budget.sheet.next_month') ?>">›</a>
  <a class="btn-secondary<?= $mode === 'weeks' && $periodYm === $curYm ? ' is-active' : '' ?>" href="<?= e($urlThisMonth) ?>"><?= te('budget.sheet.this_month') ?></a>
  <a class="btn-secondary" href="<?= e($urlThisWeek) ?>"><?= te('budget.sheet.this_week') ?></a>
  <?php if ($branchOptions !== []): ?>
    <form class="bud-branch-pick" method="get" action="/budget" data-auto-filter>
      <?php if ($mode === 'year'): ?>
        <input type="hidden" name="year" value="<?= (int)$year ?>">
      <?php else: ?>
        <input type="hidden" name="ym" value="<?= e($periodYm) ?>">
        <input type="hidden" name="mode" value="<?= e($mode) ?>">
      <?php endif; ?>
      <label class="sr-only" for="budget-branch"><?= te('budget.branch.label') ?></label>
      <select id="budget-branch" name="branch" data-auto-submit title="<?= te('budget.branch.label') ?>">
        <?php foreach ($branchOptions as $opt): $bid = (int)$opt['id']; ?>
          <option value="<?= e($bid === BudgetBranch::ALL ? 'all' : (string)$bid) ?>"<?= $bid === $branchId ? ' selected' : '' ?>><?= e((string)$opt['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  <?php endif; ?>
</nav>

<?php if ($mode === 'year'): ?>
  <?php require __DIR__ . '/_year.php'; ?>
<?php else:
$fmtPct = static function ($n): string {
    return rtrim(rtrim(number_format((float)$n, 1, '.', ''), '0'), '.') . '%';
};
$target = (float)(($monthPlan['target_revenue'] ?? null) ?: ($be['target_revenue'] ?? 0));
$planRev = (float)$period['plan_revenue'];
$factRev = (float)$period['fact_revenue'];
$columns = $period['columns'];
$matrix = [
    'columns' => $columns,
    'sheet' => $period['sheet'],
    'total_label' => $mode === 'weeks' ? t('budget.sheet.col.month_total') : null,
    'detail' => true,
    'deviation' => true,
    'meta' => $blockMeta($columns),
    'footer' => null,
    'total_from' => (string)($columns[0]['from'] ?? ''),
    'total_to' => (string)($columns[count($columns) - 1]['to'] ?? ''),
];
$planBtn = '';
if (Auth::can('budget.edit') && $branchId !== BudgetBranch::ALL) {
    if ($planState === BudgetPlan::STATE_PAST || (!$canEdit && $monthPlan !== null)) {
        $planBtn = t('budget.history.open');
    } elseif ($canEdit) {
        $planBtn = t($monthPlan !== null ? 'budget.history.edit' : 'budget.history.create');
    }
}
?>
<?php if (empty($be['ok'])): ?>
  <div class="flash flash-warn"><?= te('budget.board.no_plan', ['ym' => $periodYm]) ?></div>
<?php else: ?>
  <div class="bud-tbu" role="status">
    <div class="bud-tbu-main">
      <span class="bud-tbu-label"><?= te('budget.be.target_level') ?></span>
      <strong class="bud-tbu-value"><?= e($money($target)) ?></strong>
      <span class="muted">
        — <?= te('budget.be.plan_short', ['ym' => $periodYm]) ?>
        · <?= te('budget.be.fixed') ?> <?= e($money($be['fixed_opex'] ?? 0)) ?>
        · <?= te('budget.be.break_even') ?> <?= e($money($be['be_revenue'] ?? 0)) ?>
        <?php if ((float)($be['target_profit'] ?? 0) > 0): ?>
          · <?= te('budget.be.with_profit', ['profit' => $money($be['target_profit'])]) ?> <?= e($money($be['be_revenue_with_profit'] ?? 0)) ?>
        <?php endif; ?>
      </span>
    </div>
    <div class="bud-tbu-cmp muted">
      <?= te('budget.sheet.plan_rev') ?>: <?= e($money($planRev)) ?>
      · <?= te('budget.sheet.fact_rev') ?>: <?= e($money($factRev)) ?>
      (<?= e($fmtPct($target > 0 ? 100.0 * $factRev / $target : 0)) ?> <?= te('budget.be.of_target') ?>)<?= $totalsLine() ?>
    </div>
    <?php if (BudgetIncomePlansRepository::ready()): $incomeBadgeNow = $incomeBadge($periodYm); ?>
      <div class="bud-tbu-cmp">
        <a href="<?= e(BudgetIncomeLink::url($periodYm, null, $branchId)) ?>"><?= te('budget.income_link.open') ?></a>
        <?php if ($incomeBadgeNow !== null): ?>
          <a class="bud-income-badge bud-income-badge-<?= e($incomeBadgeNow['status']) ?>" href="<?= e($incomeBadgeNow['href']) ?>" title="<?= e($incomeBadgeNow['title']) ?>"><?= e($incomeBadgeNow['label']) ?></a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php require __DIR__ . '/_matrix.php'; ?>

<?php if ($planBtn !== ''): ?>
  <div class="page-actions">
    <a class="btn-secondary" href="/budget/plan/edit?ym=<?= e($periodYm) ?><?= e($branchQs) ?>"><?= e($planBtn) ?></a>
  </div>
<?php elseif ($branchId === BudgetBranch::ALL && Auth::can('budget.edit')): ?>
  <p class="muted"><?= te('budget.branch.pick_to_edit') ?></p>
<?php endif; ?>
<?php endif; ?>
<?php foreach ($blockHtml as $html): ?>
  <?= (string)$html ?>
<?php endforeach; ?>
