<?php
declare(strict_types=1);
/** @var int $year */
/** @var list<array<string,mixed>> $lines */
/** @var array<string,mixed> $meta */

$fmt = static function ($v): string {
    return number_format((float)$v, 2, '.', ' ');
};
$prev = $year - 1;
$next = $year + 1;
$financeOn = !empty($meta['finance_enabled']);
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <h1><?= te('abcd.reconcile.title') ?></h1>
      <p class="muted"><?= te('abcd.reconcile.hint') ?></p>
    </div>
    <div class="page-actions">
      <a class="btn-secondary" href="/abcd"><?= te('abcd.menu.matrix') ?></a>
      <?php if ($financeOn): ?>
        <a class="btn-secondary" href="/finance/directions?year=<?= (int)$year ?>"><?= te('abcd.reconcile.link_directions') ?></a>
      <?php endif; ?>
    </div>
  </div>
</section>

<nav class="abcd-nav" aria-label="<?= te('abcd.reconcile.nav_aria') ?>">
  <a href="/abcd/reconcile?year=<?= (int)$prev ?>">[<?= (int)$prev ?>]</a>
  <span><?= te('abcd.reconcile.year') ?>: <b><?= (int)$year ?></b></span>
  <a href="/abcd/reconcile?year=<?= (int)$next ?>">[<?= (int)$next ?>]</a>
</nav>

<?php if (!$financeOn): ?>
  <p class="flash flash-warn"><?= te('abcd.reconcile.finance_off') ?></p>
<?php endif; ?>

<div class="table-wrap">
<table class="data">
<thead>
<tr>
  <th><?= te('abcd.reconcile.col.direction') ?></th>
  <th><?= te('abcd.reconcile.col.mode') ?></th>
  <th class="num"><?= te('abcd.reconcile.col.rev_abcd') ?></th>
  <th class="num"><?= te('abcd.reconcile.col.rev_fin') ?></th>
  <th class="num"><?= te('abcd.reconcile.col.d_rev') ?></th>
  <th class="num"><?= te('abcd.reconcile.col.pay_abcd') ?></th>
  <th class="num"><?= te('abcd.reconcile.col.pay_fin') ?></th>
  <th class="num"><?= te('abcd.reconcile.col.d_pay') ?></th>
  <th class="num"><?= te('abcd.reconcile.col.mat_abcd') ?></th>
  <th class="num"><?= te('abcd.reconcile.col.mat_fin') ?></th>
  <th class="num"><?= te('abcd.reconcile.col.d_mat') ?></th>
</tr>
</thead>
<tbody>
<?php if ($lines === []): ?>
  <tr><td colspan="11" class="muted"><?= te('abcd.reconcile.empty') ?></td></tr>
<?php else: ?>
  <?php foreach ($lines as $line): ?>
    <?php
    $mode = (string)($line['cogs_mode'] ?? '');
    $modeLabel = $mode === 'actual'
        ? t('procedures.type.cogs_mode.actual')
        : ($mode === 'norms' ? t('procedures.type.cogs_mode.norms') : '—');
    ?>
    <tr>
      <td><?= e((string)$line['name']) ?></td>
      <td class="muted"><?= e($modeLabel) ?></td>
      <td class="num"><?= e($fmt($line['abcd']['revenue'] ?? 0)) ?></td>
      <td class="num"><?= e($fmt($line['finance']['revenue'] ?? 0)) ?></td>
      <td class="num"><?= e($fmt($line['delta']['revenue'] ?? 0)) ?></td>
      <td class="num"><?= e($fmt($line['abcd']['pay'] ?? 0)) ?></td>
      <td class="num"><?= e($fmt($line['finance']['pay'] ?? 0)) ?></td>
      <td class="num"><?= e($fmt($line['delta']['pay'] ?? 0)) ?></td>
      <td class="num"><?= e($fmt($line['abcd']['materials'] ?? 0)) ?></td>
      <td class="num"><?= e($fmt($line['finance']['materials'] ?? 0)) ?></td>
      <td class="num"><?= e($fmt($line['delta']['materials'] ?? 0)) ?></td>
    </tr>
  <?php endforeach; ?>
<?php endif; ?>
</tbody>
</table>
</div>

<p class="muted"><?= te('abcd.reconcile.footnote') ?></p>
<?php if (isset($meta['payroll_gap']) && $meta['payroll_gap'] !== null): ?>
  <p class="muted"><?= te('abcd.reconcile.payroll_gap') ?>: <?= e($fmt($meta['payroll_gap'])) ?></p>
<?php endif; ?>
