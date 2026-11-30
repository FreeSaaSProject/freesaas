<?php
declare(strict_types=1);
/** @var array<string,mixed> $history */
/** @var bool $canEdit */
/** @var int $branchId */
/** @var string $branchQs */
/** @var callable $blockMeta extension meta rows → matrix meta (views/sheet.php) */
/** @var callable $totalsLine extension totals → « · label: value» (views/sheet.php) */
/** @var callable $incomeBadge income plan status badge of a month (views/sheet.php) */
$year = (int)$history['year'];
$months = (array)$history['months'];
$totals = (array)$history['totals'];
$money = static function ($n): string {
    return number_format((float)$n, 0, '.', ' ');
};
$pct = static function ($n): string {
    return rtrim(rtrim(number_format((float)$n, 1, '.', ''), '0'), '.') . '%';
};
$dash = '<span class="muted">—</span>';
$columns = [];
$footer = [];
$sumRow = [];
$revRow = [];
$canOpenPlan = Auth::can('budget.edit') && $branchId !== BudgetBranch::ALL;
foreach ($months as $m) {
    $ym = (string)$m['ym'];
    $state = (string)$m['state'];
    $columns[] = [
        'key' => $ym,
        'label' => t('budget.month.' . (int)substr($ym, 5, 2)),
        'state' => $state,
        'href' => '/budget?ym=' . rawurlencode($ym) . '&mode=weeks' . $branchQs,
        'title' => t('budget.history.drill'),
        'from' => (string)$m['span_from'],
        'to' => (string)$m['span_to'],
        'badge' => !empty($m['has_plan']) ? $incomeBadge($ym) : null,
    ];
    $sumRow[] = empty($m['has_plan']) ? $dash : e($pct($m['pct_sum']));
    $revRow[] = (int)$m['revisions'] > 0 ? (string)(int)$m['revisions'] : $dash;
    $href = '/budget/plan/edit?ym=' . e($ym) . e($branchQs);
    if (!$canOpenPlan) {
        $footer[] = '';
    } elseif ($state === 'past' || (!$canEdit && !empty($m['has_plan']))) {
        $footer[] = '<a class="btn-secondary" href="' . $href . '">' . te('budget.history.open') . '</a>';
    } elseif ($canEdit) {
        $footer[] = '<a class="btn-secondary" href="' . $href . '">' . te(!empty($m['has_plan']) ? 'budget.history.edit' : 'budget.history.create') . '</a>';
    } else {
        $footer[] = '';
    }
}
$spanFroms = array_filter(array_column($columns, 'from'));
$spanTos = array_filter(array_column($columns, 'to'));
$matrix = [
    'total_from' => $spanFroms !== [] ? min($spanFroms) : '',
    'total_to' => $spanTos !== [] ? max($spanTos) : '',
    'columns' => $columns,
    'sheet' => (array)$history['sheet'],
    'total_label' => t('budget.history.col.year'),
    'detail' => false,
    'deviation' => false,
    'meta' => array_merge(
        [['label' => t('budget.history.col.plan_sum'), 'cells' => $sumRow, 'total' => '']],
        $blockMeta($columns),
        [['label' => t('budget.history.col.revisions'), 'cells' => $revRow, 'total' => '']]
    ),
    'footer' => $footer,
];
?>
<div class="bud-tbu" role="status">
  <div class="bud-tbu-main">
    <span class="bud-tbu-label"><?= te('budget.history.totals') ?> <?= $year ?></span>
    <span class="muted">
      <?= te('budget.history.col.target') ?>: <?= e($money($totals['target'] ?? 0)) ?>
      · <?= te('budget.history.col.income') ?>: <?= e($money($totals['income'] ?? 0)) ?>
      · <?= te('budget.history.col.plan') ?>: <?= e($money($totals['plan'] ?? 0)) ?>
      · <?= te('budget.history.col.fact') ?>: <?= e($money($totals['fact'] ?? 0)) ?><?= $totalsLine() ?>
    </span>
  </div>
</div>

<?php require __DIR__ . '/_matrix.php'; ?>
