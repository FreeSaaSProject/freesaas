<?php
declare(strict_types=1);
$showDisabled = !empty($showDisabled);
$disabledCount = (int)($disabledCount ?? 0);
$enabledCount = (int)($enabledCount ?? 0);
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <?php if ($disabledCount > 0): ?>
        <?php if ($showDisabled): ?>
          <a href="/crm/pipelines"><?= te('crm.pipelines.hide_disabled') ?></a>
        <?php else: ?>
          <a href="/crm/pipelines?show_disabled=1"><?= te('crm.pipelines.show_disabled', ['n' => (string)$disabledCount]) ?></a>
        <?php endif; ?>
      <?php endif; ?>
    </div>
    <?php if ($canEdit): ?>
    <div class="page-actions">
      <a class="btn-primary" href="/crm/pipelines/new"><?= te('crm.pipelines.new') ?></a>
    </div>
    <?php endif; ?>
  </div>
</section>
<?php if (!$items): ?>
  <p class="muted"><?= te('crm.pipelines.empty') ?></p>
<?php endif; ?>
<?php foreach ($items as $p):
    $pid = (int)$p['id'];
    $on = !empty($p['enabled']);
    $dealsCount = (int)($p['deals_count'] ?? 0);
?>
  <section class="crm-pipeline-block<?= $on ? '' : ' is-disabled' ?>">
    <h2>
      <?php if ($canEdit): ?>
        <a href="/crm/pipelines/<?= $pid ?>/edit"><?= e((string)$p['name']) ?></a>
      <?php else: ?>
        <?= e((string)$p['name']) ?>
      <?php endif; ?>
      <span class="muted"><?= te('crm.kind.' . ((string)$p['kind'] === 'lead' ? 'lead' : 'sale')) ?></span>
      <?php if (!$on): ?><span class="muted">(<?= te('core.common.off') ?>)</span><?php endif; ?>
      <span class="muted"><?= te('crm.pipelines.deals_n', ['n' => (string)$dealsCount]) ?></span>
    </h2>
    <?php if ($canEdit): ?>
    <div class="crm-inline-actions">
      <form method="post" action="/crm/pipelines<?= $showDisabled ? '?show_disabled=1' : '' ?>">
        <input type="hidden" name="action" value="set_enabled">
        <input type="hidden" name="id" value="<?= $pid ?>">
        <input type="hidden" name="enabled" value="<?= $on ? '0' : '1' ?>">
        <button class="btn-sm" type="submit"<?= ($on && $enabledCount <= 1) ? ' disabled' : '' ?>>
          <?= $on ? te('crm.pipelines.disable') : te('crm.pipelines.enable') ?>
        </button>
      </form>
      <?php if ($dealsCount < 1): ?>
      <form method="post" action="/crm/pipelines<?= $showDisabled ? '?show_disabled=1' : '' ?>"
            onsubmit="return confirm(<?= tj('crm.pipelines.delete_confirm') ?>);">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= $pid ?>">
        <button class="btn-sm" type="submit"<?= ($on && $enabledCount <= 1) ? ' disabled' : '' ?>><?= te('core.common.delete') ?></button>
      </form>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <ol>
      <?php foreach ($p['stages'] as $s): ?>
        <li>
          <?php if ($canEdit): ?>
            <a href="/crm/stages/<?= (int)$s['id'] ?>/edit"><?= e((string)$s['name']) ?></a>
          <?php else: ?>
            <?= e((string)$s['name']) ?>
          <?php endif; ?>
          <span class="muted"><?= e((string)$s['code']) ?> / <?= e((string)$s['semantic']) ?></span>
        </li>
      <?php endforeach; ?>
    </ol>
    <?php if ($canEdit): ?>
      <p><a href="/crm/stages/new?pipeline_id=<?= $pid ?>"><?= te('crm.stages.new') ?></a></p>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
