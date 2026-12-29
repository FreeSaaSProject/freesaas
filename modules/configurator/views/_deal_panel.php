<?php
declare(strict_types=1);
/**
 * Scope panel on the lead / deal card (EventBus crm.deal.sections).
 *
 * @var int $dealId
 * @var bool $isLead
 * @var array<string,mixed>|null $data stored configuration
 * @var array<string,mixed> $catalog
 * @var array<string,mixed>|null $resolved
 * @var array<string,list<array<string,mixed>>>|null $plan
 * @var string $link
 * @var list<array{name:string,actions:list<array{kind:string,label:string,href:string}>}> $share
 */
Assets::need('configurator');
$openCount = 0;
if ($resolved !== null) {
    $openCount = count($resolved['open']['integrations']);
    foreach ($resolved['open']['options'] as $ids) {
        $openCount += count($ids);
    }
}
$picked = $resolved !== null ? count($resolved['items']) : 0;
$canEdit = Auth::can('configurator.edit');
$plan = is_array($plan ?? null) ? $plan : [];
$hasPlan = false;
foreach ($plan as $rows) {
    $hasPlan = $hasPlan || $rows !== [];
}
?>
<section class="crm-panel cfgr-panel">
  <h2><?= te('configurator.panel.title') ?></h2>
  <?php if ($data === null || $picked === 0): ?>
    <p class="muted"><?= te('configurator.panel.empty_hint') ?></p>
  <?php else: ?>
    <p class="muted">
      <?= te('configurator.origin.' . (string)$data['origin']) ?>
      <?php if ((int)$data['updated_at'] > 0): ?>· <?= e(I18n::formatDate((int)$data['updated_at'], 'datetime')) ?><?php endif; ?>
      <?php if ($data['industry'] !== '' && ConfiguratorIndustries::label((string)$data['industry']) !== ''): ?>· <?= e(ConfiguratorIndustries::label((string)$data['industry'])) ?><?php endif; ?>
    </p>
    <?php if ($isLead && $data['origin'] === ConfiguratorStore::ORIGIN_SITE): ?>
      <p class="muted"><?= te('configurator.panel.lead_hint') ?></p>
    <?php endif; ?>
    <?php require __DIR__ . '/_matrix.php'; ?>
    <?php if ($data['other'] !== ''): ?>
      <p><strong><?= te('configurator.other') ?>:</strong> <?= e_nl((string)$data['other']) ?></p>
    <?php endif; ?>
    <?php if ($openCount > 0): ?>
      <p class="muted"><?= te('configurator.panel.open', ['n' => $openCount]) ?></p>
    <?php endif; ?>
    <?php if ($hasPlan): ?>
      <details class="cfgr-plan-fold" open>
        <summary><?= te('configurator.panel.plan') ?></summary>
        <?php foreach ($plan as $queue => $rows):
            if ($rows === []) {
                continue;
            } ?>
          <p class="cfgr-plan-q"><strong><?= te('configurator.queue.' . $queue) ?></strong> <span class="muted"><?= count($rows) ?></span></p>
          <ul class="cfgr-plan-list">
            <?php foreach ($rows as $row): ?>
              <li><?= e((string)$row['name']) ?><?php if ((string)$row['title'] !== ''): ?> <span class="muted">— <?= e((string)$row['title']) ?></span><?php endif; ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endforeach; ?>
      </details>
    <?php endif; ?>
  <?php endif; ?>

  <h3 class="cfgr-panel-sub"><?= te('configurator.deal.link') ?></h3>
  <?php require __DIR__ . '/_share.php'; ?>

  <p class="cfgr-panel-actions">
    <a class="btn-sm" href="/configurator/deals/<?= $dealId ?>"><?= te($picked === 0
        ? ($canEdit ? 'configurator.panel.fill' : 'configurator.panel.open_view')
        : ($canEdit ? 'configurator.panel.open_edit' : 'configurator.panel.open_view')) ?></a>
  </p>
</section>
