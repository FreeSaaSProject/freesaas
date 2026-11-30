<?php
declare(strict_types=1);
/**
 * Income planning of a month (/budget/income): metrics of the registry, specialists × services, services,
 * month or weeks scale, inline plan cells.
 *
 * @var array{type:string,message:string}|null $flash
 * @var bool $ready
 * @var string $periodYm
 * @var string $mode month|weeks
 * @var string $week selected week (Y-m-d, Monday)
 * @var int $branchId
 * @var string $branchQs
 * @var list<array{id:int,name:string}> $branchOptions
 * @var bool $canEdit
 * @var array<string,mixed> $facts BudgetIncomeFacts::collectMonth()
 * @var array<string,mixed>|null $monthPlan
 * @var array<string,array<string,mixed>> $planLines
 * @var array<string,mixed>|null $weekMatrix
 * @var array<string,mixed> $link BudgetIncomeLink::check()
 * @var float|null $servicesRevenue
 * @var float|null $planTarget
 * @var list<array<string,mixed>> $reasons
 * @var string $urlPrev
 * @var string $urlNext
 * @var string $urlMonth
 * @var string $urlWeeks
 */
$canEdit = !empty($canEdit);
// What the income planning is set to plan (settings «Income planning»): hidden metrics are not collected at all.
$showStaff = BudgetIncomeMetrics::isEnabled('staff:*');
$showSg = BudgetIncomeMetrics::isEnabled('sg:*');
$showGoods = BudgetIncomeMetrics::isEnabled('good:*');
$staffEditable = BudgetIncomeMetrics::isEditable('staff:*');
$disabledMetrics = BudgetIncomeMetrics::disabledList();
$metrics = is_array($facts['metrics'] ?? null) ? $facts['metrics'] : [];
$bridge = is_array($facts['bridge'] ?? null) ? $facts['bridge'] : [];
$staff = is_array($facts['staff'] ?? null) ? $facts['staff'] : [];
$staffGoods = is_array($facts['staff_goods'] ?? null) ? $facts['staff_goods'] : [];
$goods = is_array($facts['goods'] ?? null) ? $facts['goods'] : [];
$weekMeta = is_array($weekMatrix['weeks'] ?? null) ? $weekMatrix['weeks'] : [];
$branchVal = $branchId === BudgetBranch::ALL ? 'all' : (string)$branchId;
$canPlanBudget = Auth::can('budget.edit') && $branchId !== BudgetBranch::ALL;
$inForm = $canEdit && $mode === 'month';

$fmt = static function ($n): string {
    if ($n === null || $n === '') {
        return '—';
    }
    return number_format((float)$n, 0, '.', ' ');
};
$pctDone = static function (float $plan, ?float $fact): string {
    if ($plan <= 0 || $fact === null) {
        return '—';
    }
    return rtrim(rtrim(number_format(100.0 * $fact / $plan, 1, '.', ''), '0'), '.') . '%';
};
$planOf = static function (string $mid) use ($planLines): array {
    return $planLines[$mid] ?? ['plan_value' => 0, 'plan_count' => 0, 'plan_amount' => 0];
};
/** A plan number: a click-to-edit cell (its input is part of the month form) or a plain number. */
$planCell = static function (string $metricId, float $value, string $field, string $weekStart, bool $editable) use ($canEdit, $inForm, $fmt): string {
    if (!$canEdit || !$editable) {
        return '<span class="bud-plan-static">' . e($fmt($value)) . '</span>';
    }
    $attrs = ' class="bud-plan-cell" data-metric-id="' . e($metricId) . '" data-field="' . e($field) . '" data-value="' . e((string)$value) . '"';
    if ($weekStart !== '') {
        $attrs .= ' data-week-start="' . e($weekStart) . '"';
    }
    $name = $inForm && $weekStart === ''
        ? ' name="lines[' . e($metricId) . '][' . ($field === 'count' ? 'plan_count' : 'plan_amount') . ']"'
        : '';
    return '<span' . $attrs . '>'
        . '<button type="button" class="bud-plan-display" title="' . te('budget.income.click_to_edit') . '">' . e($fmt($value)) . '</button>'
        . '<input class="bud-plan-input" type="number" step="any"' . $name . ' value="' . e((string)$value) . '"'
        . ' aria-label="' . te($field === 'count' ? 'budget.income.col.count' : 'budget.income.col.plan') . '">'
        . '</span>';
};
/** A fact number as a link to the records it is made of (plain text when there is nothing to open). */
$factLink = static function (string $text, string $href): string {
    return $href !== ''
        ? '<a href="' . e($href) . '" title="' . te('budget.fact_link.open') . '">' . e($text) . '</a>'
        : e($text);
};
/** «Position · shifts: N» next to a specialist's name. */
$staffMeta = static function (array $row) use ($fmt): string {
    $parts = [];
    $position = trim((string)($row['status_name'] ?? ''));
    if ($position !== '') {
        $parts[] = $position;
    }
    $parts[] = t('budget.income.shifts_n', ['n' => $fmt($row['shifts'] ?? 0)]);
    return '<span class="bud-staff-meta muted">' . e(implode(' · ', $parts)) . '</span>';
};
// Period of the facts: the weeks of the month in weeks mode (full weeks), the month otherwise.
$periodFrom = (string)($facts['from'] ?? '');
$periodTo = (string)($facts['to'] ?? '');
// (month_basis=calendar: clipped to the month; weeks: whole weeks)
$weekBounds = [];
foreach ($weekMeta as $wm) {
    $weekBounds[(string)$wm['week_start']] = [
        (string)($wm['from'] ?? $wm['week_start']),
        (string)($wm['to'] ?? date('Y-m-d', (int)strtotime((string)$wm['week_start'] . ' +6 days'))),
    ];
}
if ($weekMeta !== []) {
    $periodFrom = (string)reset($weekBounds)[0];
    $periodTo = (string)end($weekBounds)[1];
}
$weekFrom = static function (string $ws) use ($weekBounds): string {
    return $weekBounds[$ws][0] ?? $ws;
};
$weekTo = static function (string $ws) use ($weekBounds): string {
    return $weekBounds[$ws][1] ?? date('Y-m-d', (int)strtotime($ws . ' +6 days'));
};

$renderWeekSection = static function (string $title, string $hint, array $rows, bool $staffLayout) use (
    $weekMeta, $week, $planCell, $fmt, $factLink, $staffMeta, $periodFrom, $periodTo, $branchId, $weekFrom, $weekTo
): void {
    $colspan = 1 + count($weekMeta) * 2 + 3;
    ?>
  <h2><?= e($title) ?></h2>
  <?php if ($hint !== ''): ?><p class="muted"><?= e($hint) ?></p><?php endif; ?>
  <div class="table-wrap bud-sheet">
    <table class="data bud-income-weeks">
      <thead>
        <tr>
          <th rowspan="2"><?= te($staffLayout ? 'budget.income.col.staff' : 'budget.income.col.metric') ?></th>
          <?php foreach ($weekMeta as $w): $ws = (string)$w['week_start']; ?>
            <th colspan="2" class="bud-sep<?= $ws === $week ? ' bud-hcur' : '' ?>" id="week-<?= e($ws) ?>"><?= e((string)$w['label']) ?></th>
          <?php endforeach; ?>
          <th colspan="2" class="bud-sep"><?= te('budget.sheet.col.month_total') ?></th>
          <th rowspan="2" class="num bud-sep"><?= te('budget.sheet.col.delta') ?></th>
        </tr>
        <tr>
          <?php foreach ($weekMeta as $_w): ?>
            <th class="num bud-sep"><?= te('budget.income.col.plan') ?></th>
            <th class="num"><?= te('budget.income.col.fact') ?></th>
          <?php endforeach; ?>
          <th class="num bud-sep"><?= te('budget.income.col.plan') ?></th>
          <th class="num"><?= te('budget.income.col.fact') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php if ($rows === []): ?>
        <tr><td colspan="<?= (int)$colspan ?>" class="muted"><?= te('budget.income.empty') ?></td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $row):
          $mid = (string)$row['metric_id'];
          $cells = is_array($row['cells'] ?? null) ? $row['cells'] : [];
          $useCount = !empty($row['has_count']) && empty($row['has_amount']);
          $editable = !empty($row['editable']);
          $kind = (string)($row['kind'] ?? '');
          $trClass = $kind === 'staff' ? 'bud-row-staff' : ($kind === 'sg' ? 'bud-row-sg' : (!empty($row['derived']) ? 'bud-row-agg' : ''));
          ?>
        <tr<?= $trClass !== '' ? ' class="' . e($trClass) . '"' : '' ?>>
          <td<?= $kind === 'sg' ? ' class="bud-sg-name"' : '' ?>><?= e((string)$row['label']) ?><?= $staffLayout && $kind === 'staff' ? ' ' . $staffMeta($row) : '' ?></td>
          <?php foreach ($weekMeta as $w):
              $ws = (string)$w['week_start'];
              $c = $cells[$ws] ?? ['plan' => 0, 'fact' => 0, 'plan_count' => 0, 'fact_count' => 0, 'fact_available' => false];
              $planVal = $useCount ? (float)($c['plan_count'] ?? 0) : (float)($c['plan'] ?? 0);
              $factVal = $useCount ? (float)($c['fact_count'] ?? 0) : (float)($c['fact'] ?? 0);
              ?>
            <td class="num bud-sep"><?= $planCell($mid, $planVal, $useCount ? 'count' : 'amount', $ws, $editable) ?></td>
            <td class="num"><?= !empty($c['fact_available']) ? $factLink($fmt($factVal), BudgetFactLinks::forLine($mid, $weekFrom($ws), $weekTo($ws), $branchId)) : '<span class="muted">—</span>' ?></td>
          <?php endforeach; ?>
          <td class="num bud-sep"><?= e($fmt($useCount ? ($row['plan_count'] ?? 0) : ($row['plan_amount'] ?? 0))) ?></td>
          <td class="num"><?= $factLink($fmt($useCount ? ($row['fact_count'] ?? 0) : ($row['fact_amount'] ?? 0)), BudgetFactLinks::forLine($mid, $periodFrom, $periodTo, $branchId)) ?></td>
          <td class="num bud-sep"><?= e($fmt($useCount ? (float)($row['fact_count'] ?? 0) - (float)($row['plan_count'] ?? 0) : ($row['delta_amount'] ?? 0))) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
    <?php
};

// Month scale: specialist × service rows nested under their specialist, plan-only lines included.
$sgByUser = [];
$seenSg = [];
foreach ($staffGoods as $sg) {
    $uid = (int)($sg['user_id'] ?? 0);
    $gid = (int)($sg['good_id'] ?? 0);
    if ($uid < 1 || $gid < 1) {
        continue;
    }
    $mid = (string)($sg['metric_id'] ?? ('sg:' . $uid . ':' . $gid));
    $seenSg[$mid] = true;
    $sgByUser[$uid][] = ['metric_id' => $mid, 'name' => (string)($sg['name'] ?? ('#' . $gid)), 'amount' => (float)($sg['amount'] ?? 0), 'count' => (float)($sg['count'] ?? 0)];
}
$staffByUid = [];
foreach ($staff as $s) {
    $uid = (int)($s['user_id'] ?? 0);
    if ($uid > 0) {
        $staffByUid[$uid] = $s;
    }
}
$goodsShow = [];
foreach ($goods as $g) {
    $mid = (string)($g['metric_id'] ?? ('good:' . (int)($g['good_id'] ?? 0)));
    $goodsShow[$mid] = $g;
}
$planOnlyUids = [];
$planOnlyGids = [];
foreach ($planLines as $mid => $pl) {
    if (preg_match('/^sg:(\d+):(\d+)$/', (string)$mid, $mm) && !isset($seenSg[$mid])) {
        $sgByUser[(int)$mm[1]][] = ['metric_id' => (string)$mid, 'good_id' => (int)$mm[2], 'name' => '', 'amount' => 0.0, 'count' => 0.0];
        $planOnlyGids[(int)$mm[2]] = (int)$mm[2];
        if (!isset($staffByUid[(int)$mm[1]])) {
            $planOnlyUids[(int)$mm[1]] = (int)$mm[1];
        }
    } elseif (preg_match('/^staff:(\d+)$/', (string)$mid, $mm) && !isset($staffByUid[(int)$mm[1]])) {
        $planOnlyUids[(int)$mm[1]] = (int)$mm[1];
    } elseif (preg_match('/^good:(\d+)$/', (string)$mid, $mm) && !isset($goodsShow[$mid])) {
        $goodsShow[(string)$mid] = ['metric_id' => (string)$mid, 'good_id' => (int)$mm[1], 'name' => '', 'amount' => 0, 'count' => 0];
        $planOnlyGids[(int)$mm[1]] = (int)$mm[1];
    }
}
$userNames = $planOnlyUids !== [] && class_exists('UsersRepository') ? UsersRepository::staffNamesIncluding(array_values($planOnlyUids)) : [];
$goodNames = $planOnlyGids !== [] && class_exists('ProductsRepository') ? ProductsRepository::namesIncluding(array_values($planOnlyGids)) : [];
foreach ($planOnlyUids as $uid) {
    if (!isset($staffByUid[$uid])) {
        $staffByUid[$uid] = ['user_id' => $uid, 'name' => (string)($userNames[$uid] ?? ('#' . $uid)), 'status_name' => '', 'shifts' => 0, 'amount' => 0, 'count' => 0, 'metric_id' => 'staff:' . $uid];
    }
}
foreach ($sgByUser as $uid => $list) {
    foreach ($list as $i => $sg) {
        if ($sg['name'] === '') {
            $gid = (int)($sg['good_id'] ?? 0);
            $sgByUser[$uid][$i]['name'] = (string)($goodNames[$gid] ?? ('#' . $gid));
        }
    }
}
foreach ($goodsShow as $mid => $g) {
    if ((string)($g['name'] ?? '') === '') {
        $gid = (int)($g['good_id'] ?? 0);
        $goodsShow[$mid]['name'] = (string)($goodNames[$gid] ?? ('#' . $gid));
    }
}
?>
<?php if (!empty($flash['message'])): ?>
  <div class="flash flash-<?= e((string)$flash['type'] === 'ok' ? 'ok' : 'warn') ?>"><?= e((string)$flash['message']) ?></div>
<?php endif; ?>
<?php require __DIR__ . '/_notices.php'; ?>
<?php if (!$ready): ?>
  <div class="flash flash-warn"><?= te('budget.err.no_table') ?></div>
<?php endif; ?>
<?php if ($branchId === BudgetBranch::ALL && Auth::can('budget.edit')): ?>
  <div class="flash flash-warn"><?= te('budget.income.read_only_all') ?></div>
<?php endif; ?>
<?php if (BudgetIncomeLink::isProblem($link)): ?>
  <div class="flash flash-warn bud-income-link" data-bud-income-link="<?= e((string)$link['status']) ?>">
    <?= e((string)$link['text']) ?>
    <?php if ($canPlanBudget): ?>
      <a href="/budget/plan/edit?ym=<?= e($periodYm) ?><?= e($branchQs) ?>"><?= te('budget.income.open_plan') ?></a>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($disabledMetrics !== []): ?>
  <p class="muted bud-income-off" data-bud-income-off="<?= count($disabledMetrics) ?>">
    <?= te('budget.income.off_note') ?>
    <?= e(implode(', ', array_map(static fn(array $d): string => (string)$d['label'], $disabledMetrics))) ?>.
    <?php if (Auth::capability('SUPERADMIN_ACCESS')): ?>
      <a href="/budget/settings#income"><?= te('budget.income.off_settings') ?></a>
    <?php endif; ?>
  </p>
<?php endif; ?>

<div class="page-actions">
  <a class="btn-secondary" href="/budget?ym=<?= e($periodYm) ?>&amp;mode=weeks<?= e($branchQs) ?>"><?= te('budget.income.open_sheet') ?></a>
  <?php if ($canPlanBudget): ?>
    <a class="btn-secondary" href="/budget/plan/edit?ym=<?= e($periodYm) ?><?= e($branchQs) ?>"><?= te('budget.income.open_plan') ?></a>
  <?php endif; ?>
</div>

<nav class="pager date-day-nav bud-history-nav" aria-label="<?= te('budget.sheet.month_nav') ?>" data-pager-prev="<?= e($urlPrev) ?>" data-pager-next="<?= e($urlNext) ?>">
  <a class="btn-secondary" href="<?= e($urlPrev) ?>" title="<?= te('budget.sheet.prev_month') ?>">‹</a>
  <form class="bud-month-pick" method="get" action="/budget/income" data-auto-filter>
    <input type="hidden" name="mode" value="<?= e($mode) ?>">
    <?php if ($branchOptions !== []): ?><input type="hidden" name="branch" value="<?= e($branchVal) ?>"><?php endif; ?>
    <label class="sr-only" for="budget-income-ym"><?= te('budget.sheet.pick_month') ?></label>
    <input id="budget-income-ym" type="month" name="ym" value="<?= e($periodYm) ?>">
  </form>
  <a class="btn-secondary" href="<?= e($urlNext) ?>" title="<?= te('budget.sheet.next_month') ?>">›</a>
  <a class="btn-secondary<?= $mode === 'month' ? ' is-active' : '' ?>" href="<?= e($urlMonth) ?>"><?= te('budget.income.mode_month') ?></a>
  <a class="btn-secondary<?= $mode === 'weeks' ? ' is-active' : '' ?>" href="<?= e($urlWeeks) ?>"><?= te('budget.income.mode_weeks') ?></a>
  <?php if ($branchOptions !== []): ?>
    <form class="bud-branch-pick" method="get" action="/budget/income" data-auto-filter>
      <input type="hidden" name="ym" value="<?= e($periodYm) ?>">
      <input type="hidden" name="mode" value="<?= e($mode) ?>">
      <label class="sr-only" for="budget-income-branch"><?= te('budget.branch.label') ?></label>
      <select id="budget-income-branch" name="branch" data-auto-submit title="<?= te('budget.branch.label') ?>">
        <?php foreach ($branchOptions as $opt): $bid = (int)$opt['id']; ?>
          <option value="<?= e($bid === BudgetBranch::ALL ? 'all' : (string)$bid) ?>"<?= $bid === $branchId ? ' selected' : '' ?>><?= e((string)$opt['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  <?php endif; ?>
</nav>

<div class="bud-tbu" role="status">
  <div class="bud-tbu-main">
    <span class="bud-tbu-label"><?= te('budget.income.to_plan') ?></span>
    <strong class="bud-tbu-value"><?= e($fmt($servicesRevenue)) ?></strong>
    <span class="muted">— <?= te('budget.income.to_plan_target') ?>: <?= e($fmt($planTarget)) ?></span>
  </div>
</div>

<?php if ($canEdit && $periodYm >= date('Y-m')): ?>
  <div class="bud-income-autofill">
    <h2><?= te('budget.income.autofill_title') ?></h2>
    <p class="muted"><?= te('budget.income.autofill_hint') ?></p>
    <form method="post" action="/budget/income" class="bud-income-autofill-form">
      <input type="hidden" name="action" value="autofill">
      <input type="hidden" name="ym" value="<?= e($periodYm) ?>">
      <input type="hidden" name="mode" value="<?= e($mode) ?>">
      <?php if ($branchOptions !== []): ?><input type="hidden" name="branch" value="<?= e($branchVal) ?>"><?php endif; ?>
      <label><?= te('budget.income.autofill_base') ?>
        <select name="base">
          <option value="prev_month"><?= te('budget.income.autofill_prev_month') ?></option>
          <option value="prev_year"><?= te('budget.income.autofill_prev_year') ?></option>
        </select>
      </label>
      <label><?= te('budget.income.autofill_uplift') ?>
        <input type="number" name="uplift_pct" step="0.1" value="0" class="bud-income-uplift"> %
      </label>
      <label class="check">
        <input type="hidden" name="empty_only" value="0">
        <input type="checkbox" name="empty_only" value="1" checked>
        <?= te('budget.income.autofill_empty_only') ?>
      </label>
      <button type="submit" class="btn-primary"><?= te('budget.income.autofill_run') ?></button>
    </form>
  </div>
<?php endif; ?>

<?php if ($reasons !== []): ?>
  <div class="bud-income-reasons">
    <h2><?= te('budget.income.reasons_title') ?></h2>
    <ul>
      <?php foreach ($reasons as $r):
          if (!is_array($r)) {
              continue;
          }
          $key = (string)($r['message_key'] ?? '');
          $msg = $key !== '' ? t($key, [
              'user' => (string)($r['user_id'] ?? ''),
              'days' => (string)($r['days'] ?? ''),
              'factor' => (string)($r['factor'] ?? ''),
              'metric' => (string)($r['metric_id'] ?? ''),
          ]) : (string)($r['code'] ?? ''); ?>
        <li><?= e($msg) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<div class="bud-income-bridge">
  <h2><?= te('budget.income.bridge_title') ?></h2>
  <p class="muted"><?= te('budget.income.bridge_hint') ?></p>
  <table class="data">
    <tbody>
      <tr><td><?= te('budget.income.bridge.cash') ?></td><td class="num"><?= e($fmt($bridge['cash'] ?? null)) ?></td></tr>
      <tr><td><?= te('budget.income.bridge.services') ?></td><td class="num"><?= e($fmt($bridge['services'] ?? null)) ?></td></tr>
      <?php if (BudgetIncomeMetrics::isEnabled('certificates_net')): ?>
      <tr><td><?= te('budget.income.bridge.certs') ?></td><td class="num"><?= e($fmt($bridge['certificates_net'] ?? null)) ?></td></tr>
      <?php endif; ?>
      <?php if (BudgetIncomeMetrics::isEnabled('bonuses_net')): ?>
      <tr><td><?= te('budget.income.bridge.bonuses') ?></td><td class="num"><?= e($fmt($bridge['bonuses_net'] ?? null)) ?></td></tr>
      <?php endif; ?>
      <tr class="bud-row-bold"><td><?= te('budget.income.bridge.residual') ?></td><td class="num"><?= e($fmt($bridge['residual'] ?? null)) ?></td></tr>
    </tbody>
  </table>
</div>

<?= $inForm ? '<form method="post" action="/budget/income"' : '<div' ?> class="bud-income-plan" data-bud-income data-bud-endpoint="/budget/income" data-bud-error="<?= te('budget.income.err.save') ?>">
  <input type="hidden" name="ym" value="<?= e($periodYm) ?>">
  <input type="hidden" name="mode" value="<?= e($mode) ?>">
  <?php if ($branchOptions !== []): ?><input type="hidden" name="branch" value="<?= e($branchVal) ?>"><?php endif; ?>
  <?php if ($inForm): ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="merge" value="1">
  <?php endif; ?>
  <?php if ($canEdit): ?><p class="muted"><?= te('budget.income.click_hint') ?></p><?php endif; ?>

<?php if ($mode === 'weeks'): ?>
  <?php if ($weekMeta === []): ?>
    <div class="flash flash-warn"><?= te('budget.income.empty') ?></div>
  <?php else: ?>
    <?php $renderWeekSection(t('budget.income.funnel_title'), '', (array)($weekMatrix['metric_rows'] ?? []), false); ?>
    <?php if ($showStaff): ?>
      <?php $renderWeekSection(t('budget.income.staff_title'), t('budget.income.staff_hint'), (array)($weekMatrix['staff_rows'] ?? []), true); ?>
    <?php endif; ?>
    <?php if ($showGoods): ?>
      <?php $renderWeekSection(t('budget.income.goods_title'), t('budget.income.goods_hint'), (array)($weekMatrix['good_rows'] ?? []), false); ?>
    <?php endif; ?>
  <?php endif; ?>
<?php else: ?>
  <h2><?= te('budget.income.funnel_title') ?></h2>
  <div class="table-wrap bud-sheet">
    <table class="data bud-income-table">
      <thead>
        <tr>
          <th><?= te('budget.income.col.metric') ?></th>
          <th class="num"><?= te('budget.income.col.plan') ?></th>
          <th class="num"><?= te('budget.income.col.fact') ?></th>
          <th class="num">%</th>
          <th class="num"><?= te('budget.sheet.col.delta') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach (BudgetIncomeMetrics::catalog() as $meta):
          $mid = (string)$meta['id'];
          if (empty($meta['plannable']) || (empty($meta['active']) && !isset($planLines[$mid]))) {
              continue;
          }
          $fact = $metrics[$mid] ?? BudgetIncomeFacts::na();
          $avail = !empty($fact['available']);
          $pl = $planOf($mid);
          $planAmt = (float)($pl['plan_amount'] ?: $pl['plan_value']);
          $planCnt = (float)$pl['plan_count'];
          $useCount = !empty($meta['has_count']) && empty($meta['has_amount']);
          $planShow = $useCount ? $planCnt : $planAmt;
          $factShow = $avail ? (float)($useCount ? $fact['count'] : $fact['amount']) : null;
          $editable = !empty($meta['editable']);
          $href = $avail ? BudgetFactLinks::forLine($mid, $periodFrom, $periodTo, $branchId) : '';
          ?>
        <tr<?= !$editable ? ' class="bud-row-agg"' : '' ?>>
          <td>
            <?= te((string)$meta['label_key']) ?>
            <?php if (!empty($meta['derived'])): ?> <span class="muted"><?= te('budget.income.aggregate_mark') ?></span><?php endif; ?>
            <?php if (empty($meta['active'])): ?> <span class="muted"><?= te('budget.income.module_off') ?></span><?php endif; ?>
          </td>
          <td class="num">
            <?php if (!empty($meta['has_amount'])): ?><?= $planCell($mid, $planAmt, 'amount', '', $editable) ?><?php endif; ?>
            <?php if (!empty($meta['has_count'])): ?>
              <span class="bud-income-count"><span class="muted"><?= te('budget.income.col.count') ?></span> <?= $planCell($mid, $planCnt, 'count', '', $editable) ?></span>
            <?php endif; ?>
          </td>
          <td class="num">
            <?php if (!$avail): ?>
              <span class="muted" title="<?= te('budget.income.na_hint') ?>"><?= te('budget.income.na') ?></span>
            <?php else: ?>
              <?php if (!empty($meta['has_amount'])): ?><?= $factLink($fmt($fact['amount']), $href) ?><?php endif; ?>
              <?php if (!empty($meta['has_count'])): ?>
                <?= !empty($meta['has_amount']) ? '<span class="muted">(' . e($fmt($fact['count'])) . ')</span>' : $factLink($fmt($fact['count']), $href) ?>
              <?php endif; ?>
            <?php endif; ?>
          </td>
          <td class="num"><?= e($pctDone($planShow, $factShow)) ?></td>
          <td class="num"><?= $factShow === null ? '—' : e($fmt($factShow - $planShow)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($showStaff): ?>
  <h2><?= te('budget.income.staff_title') ?></h2>
  <p class="muted"><?= te($showSg ? 'budget.income.staff_hint' : 'budget.income.staff_hint_total') ?></p>
  <div class="table-wrap bud-sheet">
    <table class="data bud-income-table">
      <thead>
        <tr>
          <th><?= te('budget.income.col.staff') ?></th>
          <th class="num"><?= te('budget.income.col.plan') ?></th>
          <th class="num"><?= te('budget.income.col.fact') ?></th>
          <th class="num"><?= te('budget.income.col.count_plan') ?></th>
          <th class="num"><?= te('budget.income.col.count_fact') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php if ($staffByUid === []): ?>
        <tr><td colspan="5" class="muted"><?= te('budget.income.empty') ?></td></tr>
      <?php endif; ?>
      <?php foreach ($staffByUid as $uid => $s):
          $mid = (string)($s['metric_id'] ?? ('staff:' . $uid));
          $pl = $planOf($mid);
          $href = BudgetFactLinks::forLine($mid, $periodFrom, $periodTo, $branchId); ?>
        <tr class="bud-row-staff">
          <td><?= e((string)$s['name']) ?> <?= $staffMeta($s) ?></td>
          <td class="num"><?= $planCell($mid, (float)($pl['plan_amount'] ?? 0), 'amount', '', $staffEditable) ?></td>
          <td class="num"><?= $factLink($fmt($s['amount'] ?? 0), $href) ?></td>
          <td class="num"><?= $planCell($mid, (float)($pl['plan_count'] ?? 0), 'count', '', $staffEditable) ?></td>
          <td class="num"><?= $factLink($fmt($s['count'] ?? 0), $href) ?></td>
        </tr>
        <?php foreach ($showSg ? ($sgByUser[$uid] ?? []) : [] as $sg):
            $sgMid = (string)$sg['metric_id'];
            $sgPl = $planOf($sgMid);
            $sgHref = BudgetFactLinks::forLine($sgMid, $periodFrom, $periodTo, $branchId); ?>
          <tr class="bud-row-sg">
            <td class="bud-sg-name">↳ <?= e((string)$sg['name']) ?></td>
            <td class="num"><?= $planCell($sgMid, (float)($sgPl['plan_amount'] ?? 0), 'amount', '', true) ?></td>
            <td class="num"><?= $factLink($fmt($sg['amount']), $sgHref) ?></td>
            <td class="num"><?= $planCell($sgMid, (float)($sgPl['plan_count'] ?? 0), 'count', '', true) ?></td>
            <td class="num"><?= $factLink($fmt($sg['count']), $sgHref) ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php endif; ?>

  <?php if ($showGoods): ?>
  <h2><?= te('budget.income.goods_title') ?></h2>
  <p class="muted"><?= te('budget.income.goods_hint') ?></p>
  <div class="table-wrap bud-sheet">
    <table class="data bud-income-table">
      <thead>
        <tr>
          <th><?= te('budget.income.col.good') ?></th>
          <th class="num"><?= te('budget.income.col.plan') ?></th>
          <th class="num"><?= te('budget.income.col.fact') ?></th>
          <th class="num"><?= te('budget.income.col.count_plan') ?></th>
          <th class="num"><?= te('budget.income.col.count_fact') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php if ($goodsShow === []): ?>
        <tr><td colspan="5" class="muted"><?= te('budget.income.empty') ?></td></tr>
      <?php endif; ?>
      <?php foreach ($goodsShow as $mid => $g):
          $pl = $planOf((string)$mid);
          $href = BudgetFactLinks::forLine((string)$mid, $periodFrom, $periodTo, $branchId); ?>
        <tr class="bud-row-agg">
          <td><?= e((string)$g['name']) ?></td>
          <td class="num"><?= $planCell((string)$mid, (float)($pl['plan_amount'] ?? 0), 'amount', '', false) ?></td>
          <td class="num"><?= $factLink($fmt($g['amount'] ?? 0), $href) ?></td>
          <td class="num"><?= $planCell((string)$mid, (float)($pl['plan_count'] ?? 0), 'count', '', false) ?></td>
          <td class="num"><?= $factLink($fmt($g['count'] ?? 0), $href) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <?php if ($inForm): ?>
    <label class="bud-income-note"><?= te('budget.common.note') ?>
      <input name="note" maxlength="1000" value="<?= e((string)($monthPlan['note'] ?? '')) ?>">
    </label>
    <div class="page-actions">
      <button class="btn-primary" type="submit"><?= te('budget.income.save') ?></button>
    </div>
  <?php elseif (trim((string)($monthPlan['note'] ?? '')) !== ''): ?>
    <p class="muted"><?= te('budget.common.note') ?>: <?= e((string)$monthPlan['note']) ?></p>
  <?php endif; ?>
<?php endif; ?>
<?= $inForm ? '</form>' : '</div>' ?>

<?php if ($canEdit && $monthPlan !== null): ?>
  <form method="post" action="/budget/income" class="bud-income-purge" onsubmit="return confirm(<?= tj('budget.income.purge_confirm', ['ym' => $periodYm]) ?>);">
    <input type="hidden" name="action" value="purge">
    <input type="hidden" name="ym" value="<?= e($periodYm) ?>">
    <input type="hidden" name="mode" value="<?= e($mode) ?>">
    <?php if ($branchOptions !== []): ?><input type="hidden" name="branch" value="<?= e($branchVal) ?>"><?php endif; ?>
    <button type="submit" class="btn-secondary"><?= te('budget.income.purge') ?></button>
    <span class="muted"><?= te('budget.income.purge_hint') ?></span>
  </form>
<?php endif; ?>
