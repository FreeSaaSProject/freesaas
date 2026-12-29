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
?>
<?php if ($data === null || $picked === 0): ?>
<details class="crm-panel crm-panel-fold cfgr-panel">
  <summary class="crm-panel-fold-sum"><span class="crm-panel-fold-title"><?= te('configurator.panel.title') ?></span><span class="muted"><?= te('configurator.panel.empty') ?></span></summary>
  <p class="muted"><?= te('configurator.panel.empty_hint') ?></p>
  <?php if ($canEdit): ?><p><a class="btn-sm" href="/configurator/deals/<?= $dealId ?>"><?= te('configurator.panel.fill') ?></a></p><?php endif; ?>
</details>
<?php else: ?>
<section class="crm-panel cfgr-panel">
  <h2><?= te('configurator.panel.title') ?></h2>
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
  <p><a class="btn-sm" href="/configurator/deals/<?= $dealId ?>"><?= te($canEdit ? 'configurator.panel.open_edit' : 'configurator.panel.open_view') ?></a></p>
</section>
<?php endif; ?>
