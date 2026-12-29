<?php
declare(strict_types=1);
/** @var array<string,bool> $flags */
/** @var string $defaultView */
/** @var string $message */
/** @var string $error */
$flags = is_array($flags ?? null) ? $flags : [];
$deskOn = !empty($flags['desk_enabled']);
$defaultView = (($defaultView ?? 'list') === 'kanban') ? 'kanban' : 'list';
$kanbanHideEmpty = !empty($kanbanHideEmpty);
$kanbanHideStages = is_array($kanbanHideStages ?? null) ? $kanbanHideStages : [];
$kanbanHideMap = array_fill_keys(array_map('intval', $kanbanHideStages), true);
$kanbanPipelines = is_array($kanbanPipelines ?? null) ? $kanbanPipelines : [];
$noActSkipStages = is_array($noActSkipStages ?? null) ? $noActSkipStages : [];
$noActSkipMap = array_fill_keys(array_map('intval', $noActSkipStages), true);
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
    <legend><?= te('crm.settings.kanban') ?></legend>
    <p class="muted"><?= te('crm.settings.kanban_hint') ?></p>
    <input type="hidden" name="kanban_settings_form" value="1">
    <label class="check">
      <input type="checkbox" name="kanban_hide_empty" value="1"<?= $kanbanHideEmpty ? ' checked' : '' ?>>
      <?= te('crm.kanban.hide_empty') ?>
    </label>
    <?php if ($kanbanPipelines === []): ?>
      <p class="muted"><?= te('crm.pipelines.empty') ?></p>
    <?php endif; ?>
    <?php foreach ($kanbanPipelines as $pipe):
        $stages = is_array($pipe['stages'] ?? null) ? $pipe['stages'] : [];
        if ($stages === []) {
            continue;
        }
        $pipeOn = !empty($pipe['enabled']);
    ?>
      <div class="crm-settings-kanban-pipe<?= $pipeOn ? '' : ' is-disabled' ?>">
        <p class="crm-settings-kanban-pipe-name">
          <?= e((string)$pipe['name']) ?>
          <?php if (!$pipeOn): ?><span class="muted">(<?= te('core.common.off') ?>)</span><?php endif; ?>
        </p>
        <?php foreach ($stages as $stage):
            $sid = (int)$stage['id'];
            $shown = !isset($kanbanHideMap[$sid]);
        ?>
          <label class="check">
            <input type="checkbox" name="show_stages[]" value="<?= $sid ?>"<?= $shown ? ' checked' : '' ?>>
            <?= e((string)$stage['name']) ?>
          </label>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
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
    <input type="hidden" name="no_act_settings_form" value="1">
    <p class="crm-settings-no-act-label"><?= te('crm.settings.no_act_skip') ?></p>
    <p class="muted"><?= te('crm.settings.no_act_skip_hint') ?></p>
    <?php if ($kanbanPipelines === []): ?>
      <p class="muted"><?= te('crm.pipelines.empty') ?></p>
    <?php else: ?>
      <select class="crm-settings-no-act-skip" name="no_act_skip_stages[]" multiple size="8"
              aria-label="<?= te('crm.settings.no_act_skip') ?>">
        <?php foreach ($kanbanPipelines as $pipe):
            $stages = is_array($pipe['stages'] ?? null) ? $pipe['stages'] : [];
            if ($stages === []) {
                continue;
            }
            $pipeOn = !empty($pipe['enabled']);
            $groupLabel = (string)$pipe['name'];
            if (!$pipeOn) {
                $groupLabel .= ' (' . t('core.common.off') . ')';
            }
        ?>
          <optgroup label="<?= e($groupLabel) ?>">
            <?php foreach ($stages as $stage):
                $sid = (int)$stage['id'];
            ?>
              <option value="<?= $sid ?>"<?= isset($noActSkipMap[$sid]) ? ' selected' : '' ?>><?= e((string)$stage['name']) ?></option>
            <?php endforeach; ?>
          </optgroup>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>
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
