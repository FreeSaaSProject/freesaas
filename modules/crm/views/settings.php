<?php
declare(strict_types=1);
/** @var array<string,bool> $flags */
/** @var string $defaultView */
/** @var string $message */
/** @var string $error */
$flags = is_array($flags ?? null) ? $flags : [];
$deskOn = !empty($flags['desk_enabled']);
$defaultView = (($defaultView ?? 'list') === 'kanban') ? 'kanban' : 'list';
?>
<section class="page-head">
  <p class="lede"><?= te('crm.settings.lede') ?></p>
</section>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid">
  <input type="hidden" name="crm_flags_form" value="1">

  <fieldset class="form-fieldset">
    <legend><?= te('crm.settings.start_view') ?></legend>
    <p class="muted"><?= te('crm.settings.start_view_hint') ?></p>
    <label class="logo-remove">
      <input type="radio" name="default_view" value="list"<?= $defaultView === 'list' ? ' checked' : '' ?>>
      <?= te('crm.deals.view_list') ?>
    </label>
    <label class="logo-remove">
      <input type="radio" name="default_view" value="kanban"<?= $defaultView === 'kanban' ? ' checked' : '' ?>>
      <?= te('crm.deals.view_kanban') ?>
    </label>
  </fieldset>

  <fieldset class="form-fieldset">
    <legend><?= te('crm.settings.desk') ?></legend>
    <p class="muted"><?= te('crm.settings.desk_hint') ?></p>
    <label class="check">
      <input type="checkbox" name="desk_enabled" value="1"<?= $deskOn ? ' checked' : '' ?>>
      <?= te('crm.settings.flag.desk_enabled') ?>
    </label>
    <label class="check">
      <input type="checkbox" name="activities" value="1"<?= !empty($flags['activities']) ? ' checked' : '' ?>>
      <?= te('crm.settings.flag.activities') ?>
    </label>
    <label class="check">
      <input type="checkbox" name="utm_filters" value="1"<?= !empty($flags['utm_filters']) ? ' checked' : '' ?>>
      <?= te('crm.settings.flag.utm_filters') ?>
    </label>
    <label class="check">
      <input type="checkbox" name="channel_strip" value="1"<?= !empty($flags['channel_strip']) ? ' checked' : '' ?>>
      <?= te('crm.settings.flag.channel_strip') ?>
    </label>
    <label class="check">
      <input type="checkbox" name="inline_create" value="1"<?= !empty($flags['inline_create']) ? ' checked' : '' ?>>
      <?= te('crm.settings.flag.inline_create') ?>
    </label>
    <label class="check">
      <input type="checkbox" name="bulk_assign" value="1"<?= !empty($flags['bulk_assign']) ? ' checked' : '' ?>>
      <?= te('crm.settings.flag.bulk_assign') ?>
    </label>
  </fieldset>

  <fieldset class="form-fieldset">
    <legend><?= te('crm.settings.extra') ?></legend>
    <p class="muted"><?= te('crm.settings.extra_hint') ?></p>
    <label class="check">
      <input type="checkbox" name="deal_products" value="1"<?= !empty($flags['deal_products']) ? ' checked' : '' ?>>
      <?= te('crm.settings.flag.deal_products') ?>
    </label>
    <label class="check">
      <input type="checkbox" name="robots" value="1"<?= !empty($flags['robots']) ? ' checked' : '' ?>>
      <?= te('crm.settings.flag.robots') ?>
      <?php if (!empty($flags['robots'])): ?>
        — <a href="/crm/robots"><?= te('crm.menu.robots') ?></a>
      <?php endif; ?>
    </label>
    <label class="check">
      <input type="checkbox" name="contact_center" value="1"<?= !empty($flags['contact_center']) ? ' checked' : '' ?>>
      <?= te('crm.settings.flag.contact_center') ?>
      <?php if (!empty($flags['contact_center'])): ?>
        — <a href="/crm/contact-center"><?= te('crm.menu.contact_center') ?></a>
      <?php endif; ?>
    </label>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>
