<?php
declare(strict_types=1);
/**
 * @var array<string,mixed> $deal
 * @var bool $is_lead
 * @var array<string,mixed> $info ConfiguratorApi::deal()
 * @var bool $can_edit
 * @var string $slot trusted mount point (ConfiguratorWidget::slot)
 */
$dealId = (int)$deal['id'];
$hasPlan = false;
foreach ($info['plan'] as $rows) {
    $hasPlan = $hasPlan || $rows !== [];
}
?>
<section class="page-head">
  <p class="lede"><?= te($is_lead ? 'configurator.deal.lede_lead' : 'configurator.deal.lede_deal') ?></p>
</section>
<div class="page-actions">
  <a class="btn-secondary" href="/crm/deals/<?= $dealId ?>"><?= te($is_lead ? 'configurator.deal.back_lead' : 'configurator.deal.back_deal') ?></a>
</div>

<?php if ($info['configured']): ?>
  <p class="muted">
    <?= te('configurator.origin.' . (string)$info['origin']) ?>
    <?php if ((int)$info['updated_at'] > 0): ?>· <?= e(I18n::formatDate((int)$info['updated_at'], 'datetime')) ?><?php endif; ?>
  </p>
<?php endif; ?>

<h2><?= te('configurator.deal.picks') ?></h2>
<?php if ($can_edit): ?>
  <?= $slot ?>
<?php else: ?>
  <p class="muted"><?= te('configurator.deal.readonly') ?></p>
<?php endif; ?>

<h2><?= te('configurator.deal.plan') ?></h2>
<?php if (!$hasPlan): ?>
  <p class="muted"><?= te('configurator.deal.plan_empty') ?></p>
<?php else: ?>
  <p class="muted"><?= te('configurator.deal.plan_lede') ?></p>
  <?php foreach ($info['plan'] as $queue => $rows):
      if ($rows === []) {
          continue;
      }
      $cmd = ConfiguratorPlan::script($rows); ?>
    <h3><?= te('configurator.queue.' . $queue) ?> <span class="muted"><?= count($rows) ?></span></h3>
    <div class="table-wrap">
    <table class="data cfgr-plan">
      <thead><tr>
        <th><?= te('configurator.plan.col_module') ?></th>
        <th><?= te('configurator.plan.col_why') ?></th>
        <th><?= te('configurator.plan.col_maturity') ?></th>
        <th><?= te('configurator.plan.col_state') ?></th>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $row): ?>
        <tr>
          <td><strong><?= e((string)$row['name']) ?></strong> <span class="muted"><?= e((string)$row['id']) ?></span></td>
          <td><?= $row['origin'] === 'chosen'
              ? e((string)$row['title'])
              : '<span class="muted">' . te('configurator.plan.dependency') . '</span>' ?></td>
          <td><?= e((string)$row['maturity']) ?></td>
          <td><?= te($row['enabled'] ? 'configurator.plan.enabled' : ($row['installed'] ? 'configurator.plan.off' : 'configurator.plan.absent')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php if ($cmd !== []): ?>
      <details class="cfgr-cmd"><summary><?= te('configurator.plan.commands', ['n' => count($cmd)]) ?></summary>
        <pre><?= e(implode("\n", $cmd)) ?></pre>
      </details>
    <?php endif; ?>
  <?php endforeach; ?>
<?php endif; ?>

<?php if ($info['not_asked'] !== []): ?>
  <h2><?= te('configurator.deal.not_asked') ?> <span class="muted"><?= count($info['not_asked']) ?></span></h2>
  <p class="muted"><?= te('configurator.deal.not_asked_lede') ?></p>
  <p class="cfgr-matrix-items">
    <?php foreach ($info['not_asked'] as $row): ?>
      <span class="cfgr-pill is-auto"><?= e((string)$row['title']) ?></span>
    <?php endforeach; ?>
  </p>
<?php endif; ?>

<h2><?= te('configurator.deal.link') ?></h2>
<?php if ((string)$info['link'] === ''): ?>
  <p class="muted"><?= te('configurator.deal.link_unavailable') ?></p>
<?php else: ?>
  <p class="muted"><?= te('configurator.deal.link_lede') ?></p>
  <p><input class="crm-copy-url cfgr-link-input" readonly value="<?= e((string)$info['link']) ?>" onclick="this.select()" aria-label="<?= te('configurator.deal.link') ?>"></p>
  <?php if ($can_edit): ?>
    <form method="post" action="/configurator/deals/<?= $dealId ?>">
      <input type="hidden" name="action" value="rotate_link">
      <button class="btn-sm" type="submit"><?= te('configurator.deal.link_rotate') ?></button>
      <span class="muted"><?= te('configurator.deal.link_rotate_hint') ?></span>
    </form>
  <?php endif; ?>
<?php endif; ?>
