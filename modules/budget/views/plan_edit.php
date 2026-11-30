<?php
declare(strict_types=1);
/** @var string $ym */
/** @var string $window */
/** @var string $variant */
/** @var float $target */
/** @var list<string> $months */
/** @var list<array<string,mixed>> $rows */
/** @var array<int,array{mode:string,pct:string,amount:string}> $values */
/** @var array<string,mixed>|null $existing */
/** @var string $error */
/** @var array<string,mixed> $guard */
/** @var list<array<string,mixed>> $revisions */
/** @var array<string,mixed> $analysis */
/** @var array<string,array<string,mixed>> $variants */
/** @var float $shift */
/** @var string $planInput pct|amount|both */
/** @var int $branchId */
/** @var list<array{id:int,name:string}> $branchOptions */
/** @var string $branchQs */
/** @var bool $canWrite */
$locked = !empty($guard['locked']);
$needsConfirm = !empty($guard['needs_confirm']);
$ro = $locked || empty($canWrite);
$dis = $ro ? ' disabled' : '';
$num = static function ($v): float {
    return (float)str_replace([',', ' '], ['.', ''], trim((string)$v));
};
$fmtMoney = static function ($n): string {
    return number_format((float)$n, 0, '.', ' ');
};
$fmtPct = static function ($n): string {
    return rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.') . '%';
};
/** Effective percent and amount of a line under the current target. @return array{0:float,1:float} */
$resolve = static function (array $v) use ($num, $target): array {
    if ($v['mode'] === 'amount') {
        $amount = $num($v['amount']);
        return [$target > 0 ? 100.0 * $amount / $target : 0.0, $amount];
    }
    $pct = $num($v['pct']);
    return [$pct, $target * $pct / 100.0];
};
$sumPct = 0.0;
$sumAmount = 0.0;
foreach ($rows as $r) {
    [$p, $a] = $resolve($values[(int)$r['article_id']]);
    $sumPct += $p;
    $sumAmount += $a;
}
$sections = BudgetSheet::sections($rows);
$refMonths = (array)$analysis['months'];
$unmapped = array_filter($rows, static function (array $r): bool {
    return (int)$r['type_id'] < 1;
});
$valueHead = $planInput === 'pct' ? 'budget.plan.col.pct' : ($planInput === 'amount' ? 'budget.plan.col.amount' : 'budget.plan.col.value');
$cols = $planInput === 'both' ? 5 : 4;
$flows = (array)($guard['flows'] ?? []);
$revTotals = static function (array $rev): array {
    $pct = 0.0;
    $amount = 0.0;
    if (is_array($rev['lines'] ?? null)) {
        foreach ($rev['lines'] as $ln) {
            $pct += (float)($ln['pct'] ?? 0);
            $amount += (float)($ln['amount'] ?? 0);
        }
    } else {
        $pct = array_sum(array_map('floatval', (array)($rev['pct'] ?? [])));
        $amount = (float)$rev['target_revenue'] * $pct / 100.0;
    }
    return [$pct, $amount];
};
?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php require __DIR__ . '/_notices.php'; ?>
<?php if ($locked): ?>
  <div class="flash flash-warn">
    <?= te('budget.plan.locked_banner', ['ym' => $ym]) ?>
    <a href="/budget?year=<?= e(substr($ym, 0, 4)) ?><?= e($branchQs) ?>"><?= te('budget.be.title') ?></a>
  </div>
<?php elseif (empty($canWrite)): ?>
  <div class="flash flash-warn"><?= te('budget.branch.read_only') ?></div>
<?php elseif ($needsConfirm): ?>
  <div class="flash flash-warn">
    <?= te('budget.plan.flows_banner', [
        'ym' => $ym,
        'n' => (int)($flows['dps_n'] ?? 0),
        'sum' => $fmtMoney($flows['dps_sum'] ?? 0),
    ]) ?>
    <?php $items = array_filter((array)($flows['items'] ?? []), 'is_array'); ?>
    <?php if ($items !== []): ?>
      <ul>
        <?php foreach ($items as $it):
            $val = $it['value'] ?? null; ?>
          <li><?= e((string)($it['label'] ?? $it['text'] ?? '')) ?><?= is_int($val) || is_float($val) ? ': ' . e($fmtMoney($val)) : '' ?></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
<?php endif; ?>
<form method="get" class="filters" data-auto-filter>
  <input type="hidden" name="window" value="<?= e($window) ?>">
  <label><?= te('budget.plan.month') ?>
    <select name="ym" data-auto-submit>
      <?php foreach ($months as $m): ?>
        <option value="<?= e($m) ?>"<?= $m === $ym ? ' selected' : '' ?>><?= e($m) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php if ($branchOptions !== []): ?>
    <label><?= te('budget.branch.label') ?>
      <select name="branch" data-auto-submit>
        <?php foreach ($branchOptions as $opt): ?>
          <option value="<?= (int)$opt['id'] ?>"<?= (int)$opt['id'] === $branchId ? ' selected' : '' ?>><?= e((string)$opt['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  <?php endif; ?>
</form>
<?php if ($existing !== null): ?>
  <p class="muted"><?= te('budget.plan.exists', ['ym' => $ym, 'date' => date('Y-m-d H:i', (int)$existing['dt_update'])]) ?></p>
<?php endif; ?>
<form method="post" class="form-grid form-wide" data-bud-plan>
  <input type="hidden" name="ym" value="<?= e($ym) ?>">
  <input type="hidden" name="window" value="<?= e($window) ?>">
  <?php if ($branchOptions !== []): ?><input type="hidden" name="branch" value="<?= (int)$branchId ?>"><?php endif; ?>
  <input type="hidden" name="variant" value="<?= e($variant) ?>" data-bud-variant-field>
  <label id="target"><?= te('budget.plan.target') ?>
    <input type="text" inputmode="decimal" name="target" value="<?= e((string)$target) ?>" size="12" data-bud-target<?= $dis ?>>
  </label>
  <p class="muted bud-plan-base">
    <?= te('budget.plan.base_avg', ['revenue' => $fmtMoney($analysis['revenue_avg'] ?? 0)]) ?>
  </p>
  <?php if (BudgetIncomePlansRepository::ready()): $incomeChk = BudgetIncomeLink::check($ym, $branchId); ?>
    <p class="bud-plan-income">
      <a href="<?= e((string)$incomeChk['href']) ?>"><?= te('budget.income_link.open') ?></a>
      <?php if (BudgetIncomeLink::isProblem($incomeChk)): ?>
        <span class="bud-income-badge bud-income-badge-<?= e((string)$incomeChk['status']) ?>"><?= $incomeChk['status'] === BudgetIncomeLink::DIFF ? te('budget.income_link.badge_diff') : te('budget.income_link.badge_missing') ?></span>
        <span class="muted"><?= e((string)$incomeChk['text']) ?></span>
      <?php elseif ($incomeChk['income'] !== null): ?>
        <span class="muted"><?= te('budget.income_link.income_sum', ['sum' => $fmtMoney($incomeChk['income'])]) ?></span>
      <?php endif; ?>
    </p>
  <?php endif; ?>
  <div class="table-wrap bud-sheet">
    <table class="data bud-plan-lines">
      <thead>
        <tr>
          <th><?= te('budget.articles.col.name') ?></th>
          <th><?= te('budget.articles.behavior') ?></th>
          <?php if ($planInput === 'both'): ?><th><?= te('budget.plan.col.mode') ?></th><?php endif; ?>
          <th class="num"><?= te($valueHead) ?></th>
          <th class="num"><?= te('budget.plan.col.resolved') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($sections as $sec): ?>
        <tr class="bud-row-section"><td colspan="<?= $cols ?>"><?= e($sec['label']) ?></td></tr>
        <?php foreach ($sec['items'] as $r):
            $aid = (int)$r['article_id'];
            $v = $values[$aid];
            [$effPct, $effAmount] = $resolve($v); ?>
          <tr data-bud-line data-mode="<?= e($v['mode']) ?>">
            <td><?= e((string)$r['name']) ?></td>
            <td><?= te('budget.articles.behavior.' . (string)$r['behavior']) ?></td>
            <?php if ($planInput === 'both'): ?>
              <td>
                <select name="mode[<?= $aid ?>]" data-bud-mode aria-label="<?= te('budget.plan.col.mode') ?>"<?= $dis ?>>
                  <option value="pct"<?= $v['mode'] === 'pct' ? ' selected' : '' ?>><?= te('budget.mode.pct') ?></option>
                  <option value="amount"<?= $v['mode'] === 'amount' ? ' selected' : '' ?>><?= te('budget.mode.amount') ?></option>
                </select>
              </td>
            <?php endif; ?>
            <td class="num">
              <?php if ($planInput !== 'amount'): ?>
                <input type="text" inputmode="decimal" class="bud-pct-input" name="pct[<?= $aid ?>]"
                       value="<?= e($v['pct']) ?>" size="6" aria-label="<?= te('budget.mode.pct') ?>"<?= $dis ?>>
              <?php endif; ?>
              <?php if ($planInput !== 'pct'): ?>
                <input type="text" inputmode="decimal" class="bud-amount-input" name="amount[<?= $aid ?>]"
                       value="<?= e($v['amount']) ?>" size="10" aria-label="<?= te('budget.mode.amount') ?>"<?= $dis ?>>
              <?php endif; ?>
            </td>
            <td class="num muted" data-bud-alt><?= e($v['mode'] === 'amount' ? $fmtPct(round($effPct, 2)) : $fmtMoney($effAmount)) ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
        <tr class="bud-row-bold">
          <td colspan="<?= $cols - 2 ?>"><strong><?= te('budget.plan.sum') ?></strong></td>
          <td class="num"><strong data-bud-pct-sum><?= e($fmtPct(round($sumPct, 2))) ?></strong></td>
          <td class="num"><strong data-bud-amount-sum><?= e($fmtMoney($sumAmount)) ?></strong></td>
        </tr>
      </tbody>
    </table>
  </div>
  <p class="muted"><?= te($planInput === 'pct' ? 'budget.plan.hint' : 'budget.plan.hint_mode') ?></p>
  <label><?= te('budget.common.note') ?>
    <input name="note" maxlength="255" value="<?= e((string)($existing['note'] ?? '')) ?>"<?= $dis ?>>
  </label>
  <?php if ($needsConfirm && !$ro): ?>
    <label class="check">
      <input type="checkbox" name="confirm" value="1" required>
      <?= te('budget.plan.confirm_label') ?>
    </label>
  <?php endif; ?>
  <div class="page-actions">
    <?php if (!$ro): ?>
      <button class="btn-primary" type="submit"><?= te('budget.plan.save') ?></button>
    <?php endif; ?>
    <a class="btn-secondary" href="/budget?ym=<?= e($ym) ?>&amp;mode=weeks<?= e($branchQs) ?>"><?= te('core.common.cancel') ?></a>
  </div>
</form>

<h2 id="reference"><?= te('budget.plan.reference') ?></h2>
<form method="get" action="/budget/plan/edit#reference" class="filters" data-bud-window-form>
  <input type="hidden" name="ym" value="<?= e($ym) ?>">
  <?php if ($branchOptions !== []): ?><input type="hidden" name="branch" value="<?= (int)$branchId ?>"><?php endif; ?>
  <label><?= te('budget.analytics.window') ?>
    <select name="window" data-bud-window>
      <?php foreach (BudgetAnalytics::WINDOWS as $w): ?>
        <option value="<?= e($w) ?>"<?= $window === $w ? ' selected' : '' ?>><?= te('budget.window.' . $w) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <noscript><button class="btn-secondary" type="submit"><?= te('budget.common.show') ?></button></noscript>
</form>
<p class="muted">
  <?= te('budget.analytics.period', [
      'from' => (string)reset($refMonths),
      'to' => (string)end($refMonths),
      'n' => (int)$analysis['months_with_revenue'],
  ]) ?>
  <?= te('budget.analytics.variants_hint', ['shift' => $fmtPct($shift)]) ?>
</p>
<?php if ((int)$analysis['months_with_revenue'] < 1): ?>
  <div class="flash flash-warn"><?= te('budget.analytics.no_revenue') ?></div>
<?php endif; ?>
<?php if ($unmapped): ?>
  <div class="flash flash-warn"><?= te('budget.analytics.unmapped', ['n' => count($unmapped)]) ?>
    <?php if (Auth::capability('SUPERADMIN_ACCESS')): ?>
      <a href="/budget/settings#articles"><?= te('budget.settings.articles') ?></a>
    <?php endif; ?>
  </div>
<?php endif; ?>
<div class="table-wrap bud-sheet">
  <table class="data bud-plan-ref">
    <thead>
      <tr>
        <th rowspan="2"><?= te('budget.articles.col.name') ?></th>
        <th class="num" colspan="2"><?= te('budget.analytics.distribution') ?></th>
        <?php foreach (BudgetScenarios::VARIANTS as $vk): ?>
          <th class="num bud-sep" colspan="2"><?= te('budget.variant.' . $vk) ?></th>
        <?php endforeach; ?>
      </tr>
      <tr>
        <th class="num"><?= te('budget.analytics.col.avg') ?></th>
        <th class="num">%</th>
        <?php foreach (BudgetScenarios::VARIANTS as $vk): ?>
          <th class="num bud-sep"><?= te('budget.analytics.col.amount') ?></th>
          <th class="num">%</th>
        <?php endforeach; ?>
      </tr>
    </thead>
    <tbody>
      <tr class="bud-row-revenue bud-row-bold">
        <td><?= te('budget.analytics.revenue') ?></td>
        <td class="num"><?= e($fmtMoney($analysis['revenue_avg'])) ?></td>
        <td class="num">100%</td>
        <?php foreach (BudgetScenarios::VARIANTS as $vk): ?>
          <td class="num bud-sep"><?= e($fmtMoney($variants[$vk]['revenue'])) ?></td>
          <td class="num">100%</td>
        <?php endforeach; ?>
      </tr>
      <?php foreach ($sections as $sec): ?>
        <tr class="bud-row-section"><td colspan="<?= 3 + 2 * count(BudgetScenarios::VARIANTS) ?>"><?= e($sec['label']) ?></td></tr>
        <?php foreach ($sec['items'] as $r): $aid = (int)$r['article_id']; ?>
          <tr>
            <td><?= e((string)$r['name']) ?></td>
            <td class="num"><?= e($fmtMoney($r['avg'])) ?></td>
            <td class="num"><?= e($fmtPct($r['pct'])) ?></td>
            <?php foreach (BudgetScenarios::VARIANTS as $vk):
                $ln = $variants[$vk]['lines'][$aid] ?? ['amount' => 0, 'pct' => 0]; ?>
              <td class="num bud-sep"><?= e($fmtMoney($ln['amount'])) ?></td>
              <td class="num"><?= e($fmtPct($ln['pct'])) ?></td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      <tr class="bud-row-bold">
        <td><?= te('budget.analytics.profit') ?></td>
        <td class="num"><?= e($fmtMoney($analysis['profit_avg'])) ?></td>
        <td class="num"><?= e($fmtPct($analysis['profit_pct'])) ?></td>
        <?php foreach (BudgetScenarios::VARIANTS as $vk): ?>
          <td class="num bud-sep"><?= e($fmtMoney($variants[$vk]['profit'])) ?></td>
          <td class="num"><?= e($fmtPct($variants[$vk]['profit_pct'])) ?></td>
        <?php endforeach; ?>
      </tr>
    </tbody>
    <?php if (!$ro): ?>
      <tfoot>
        <tr>
          <td colspan="3"></td>
          <?php foreach (BudgetScenarios::VARIANTS as $vk):
              $fill = ['variant' => $vk, 'target' => (float)$variants[$vk]['revenue'], 'pct' => [], 'amount' => []];
              foreach ((array)$variants[$vk]['lines'] as $aid => $ln) {
                  $fill['pct'][(string)(int)$aid] = (float)$ln['pct'];
                  $fill['amount'][(string)(int)$aid] = (float)$ln['amount'];
              } ?>
            <td colspan="2" class="num bud-sep">
              <a class="btn-secondary" data-bud-fill="<?= e((string)json_encode($fill)) ?>"
                 href="/budget/plan/edit?ym=<?= e($ym) ?>&amp;variant=<?= e($vk) ?>&amp;window=<?= e($window) ?><?= e($branchQs) ?>"><?= te('budget.analytics.edit_plan') ?></a>
            </td>
          <?php endforeach; ?>
        </tr>
      </tfoot>
    <?php endif; ?>
  </table>
</div>

<?php if ($revisions !== []): ?>
  <h2><?= te('budget.plan.revisions') ?></h2>
  <div class="table-wrap">
    <table class="data">
      <thead>
        <tr>
          <th><?= te('budget.history.rev.date') ?></th>
          <th><?= te('budget.history.rev.user') ?></th>
          <th class="num"><?= te('budget.plan.target') ?></th>
          <th class="num"><?= te('budget.plan.sum') ?></th>
          <th><?= te('budget.history.rev.flows') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($revisions as $rev):
          [$rp, $ra] = $revTotals($rev); ?>
        <tr>
          <td><?= e(date('Y-m-d H:i', (int)$rev['dt'])) ?></td>
          <td><?= e((string)$rev['user']) ?></td>
          <td class="num"><?= e($fmtMoney($rev['target_revenue'])) ?></td>
          <td class="num"><?= e($fmtPct(round($rp, 2))) ?> · <?= e($fmtMoney($ra)) ?></td>
          <td><?= !empty($rev['had_flows']) ? te('budget.history.rev.had_flows') : '—' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
