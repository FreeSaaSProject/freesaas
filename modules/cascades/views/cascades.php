<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

$chOptions = static function ($selected) use ($channels, $smsAvailable): string {
    $html = '';
    foreach ($channels as $c) {
        $html .= '<option value="' . (int)$c['wh_id'] . '"' . ((string)$selected === (string)(int)$c['wh_id'] ? ' selected' : '') . '>'
            . e((string)$c['name']) . '</option>';
    }
    $html .= '<option value="sms"' . ((string)$selected === 'sms' ? ' selected' : '') . '>' . te('cascades.cas.sms_step')
        . ($smsAvailable ? '' : ' — ' . te('cascades.cas.sms_off_short')) . '</option>';
    return $html;
};
?>
<section class="page-head">
  <p class="lede"><?= te('cascades.cas.lead') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php if (!$ready): ?><div class="flash flash-warn"><?= te('cascades.err.migrate') ?></div><?php endif; ?>

<?php if ($edit !== null): $steps = CascadeRunner::steps($edit); if (!$steps) { $steps = [['ch' => '', 'wait' => 30, 'until' => 'delivered']]; } ?>
<section class="cascades-card">
  <h2><?= (int)$edit['id'] > 0 ? te('cascades.cas.edit') : te('cascades.cas.new') ?></h2>
  <form method="post" action="/cascades" class="form-grid" data-cascades-cascade-form>
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
    <label><?= te('cascades.cas.name') ?>
      <input type="text" name="name" value="<?= e((string)$edit['name']) ?>" required maxlength="255" placeholder="<?= te('cascades.cas.name_ph') ?>">
    </label>
    <label class="check"><input type="checkbox" name="enabled" value="1"<?= (int)$edit['enabled'] === 1 ? ' checked' : '' ?>> <?= te('cascades.cas.enabled') ?></label>
    <fieldset class="cascades-wide cascades-modes">
      <legend><?= te('cascades.cas.mode') ?></legend>
      <label class="check"><input type="radio" name="mode" value="wait" data-cascades-mode<?= (string)$edit['mode'] !== 'wahelp' ? ' checked' : '' ?>>
        <span><strong><?= te('cascades.cas.mode_wait') ?></strong><br><small class="muted"><?= te('cascades.cas.mode_wait_hint') ?></small></span></label>
      <label class="check"><input type="radio" name="mode" value="wahelp" data-cascades-mode<?= (string)$edit['mode'] === 'wahelp' ? ' checked' : '' ?>>
        <span><strong><?= te('cascades.cas.mode_wahelp') ?></strong><br><small class="muted"><?= te('cascades.cas.mode_wahelp_hint') ?></small></span></label>
    </fieldset>

    <div class="cascades-wide" data-cascades-mode-box="wait">
      <div class="cascades-steps" data-cascades-steps>
        <?php foreach ($steps as $n => $s): ?>
          <div class="cascades-step" data-cascades-step>
            <span class="cascades-step-n" data-cascades-step-n><?= $n + 1 ?></span>
            <select name="step_ch[]" required data-cascades-step-ch>
              <option value=""><?= te('cascades.cas.pick_channel') ?></option>
              <?= $chOptions($s['ch']) ?>
            </select>
            <span class="cascades-step-wait" data-cascades-step-wait>
              <?= te('cascades.cas.wait_for') ?>
              <input type="number" name="step_wait[]" value="<?= (int)$s['wait'] ?>" min="0" max="<?= CascadeRunner::MAX_WAIT ?>" step="5">
              <?= te('cascades.cas.minutes') ?>
              <select name="step_until[]">
                <option value="delivered"<?= $s['until'] !== 'seen' ? ' selected' : '' ?>><?= te('cascades.cas.until_delivered') ?></option>
                <option value="seen"<?= $s['until'] === 'seen' ? ' selected' : '' ?>><?= te('cascades.cas.until_seen') ?></option>
              </select>
            </span>
            <button type="button" class="btn-secondary" data-cascades-step-up title="<?= te('cascades.cas.up') ?>">↑</button>
            <button type="button" class="btn-secondary" data-cascades-step-del title="<?= te('cascades.cas.remove') ?>">✕</button>
          </div>
        <?php endforeach; ?>
      </div>
      <button type="button" class="btn-secondary" data-cascades-step-add>+ <?= te('cascades.cas.add_step') ?></button>
      <p class="muted"><?= te('cascades.cas.steps_hint', ['n' => CascadeRunner::MAX_STEPS]) ?></p>
      <?php if (!$smsAvailable): ?><p class="muted"><?= te('cascades.cas.sms_off') ?></p><?php endif; ?>
    </div>

    <div class="cascades-wide" data-cascades-mode-box="wahelp">
      <label><?= te('cascades.cas.wahelp_name') ?>
        <select name="wahelp_name">
          <?php foreach (CascadeRunner::WAHELP_NAMES as $wn): ?>
            <option value="<?= e($wn) ?>"<?= (string)$edit['wahelp_name'] === $wn ? ' selected' : '' ?>><?= te('cascades.cas.wahelp_name.' . ($wn !== '' ? $wn : 'default')) ?></option>
          <?php endforeach; ?>
        </select>
        <small class="muted"><?= te('cascades.cas.wahelp_name_hint') ?></small>
      </label>
    </div>

    <div class="page-actions">
      <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
      <a class="btn-secondary" href="/cascades"><?= te('core.common.cancel') ?></a>
    </div>
  </form>
  <template data-cascades-step-tpl>
    <div class="cascades-step" data-cascades-step>
      <span class="cascades-step-n" data-cascades-step-n></span>
      <select name="step_ch[]" required data-cascades-step-ch>
        <option value=""><?= te('cascades.cas.pick_channel') ?></option>
        <?= $chOptions('') ?>
      </select>
      <span class="cascades-step-wait" data-cascades-step-wait>
        <?= te('cascades.cas.wait_for') ?>
        <input type="number" name="step_wait[]" value="30" min="0" max="<?= CascadeRunner::MAX_WAIT ?>" step="5">
        <?= te('cascades.cas.minutes') ?>
        <select name="step_until[]">
          <option value="delivered"><?= te('cascades.cas.until_delivered') ?></option>
          <option value="seen"><?= te('cascades.cas.until_seen') ?></option>
        </select>
      </span>
      <button type="button" class="btn-secondary" data-cascades-step-up title="<?= te('cascades.cas.up') ?>">↑</button>
      <button type="button" class="btn-secondary" data-cascades-step-del title="<?= te('cascades.cas.remove') ?>">✕</button>
    </div>
  </template>
  <?php if ((int)$edit['id'] > 0): ?>
    <form method="post" action="/cascades" class="cascades-inline" onsubmit="return confirm(<?= tj('cascades.cas.delete_confirm') ?>);">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
      <button class="btn-secondary cascades-danger" type="submit"><?= te('cascades.cas.delete') ?></button>
    </form>
  <?php endif; ?>
</section>
<?php else: ?>

<section class="cascades-card">
  <div class="cascades-card-head">
    <h2><?= te('cascades.cas.list') ?></h2>
    <span class="cascades-actions">
      <a class="btn-secondary" href="/cascades?view=log"><?= te('cascades.cas.log_title') ?></a>
      <?php if ($canEdit && $ready): ?><a class="btn-primary" href="/cascades?edit=new">+ <?= te('cascades.cas.new') ?></a><?php endif; ?>
    </span>
  </div>
  <div class="table-wrap">
    <table class="data">
      <thead><tr><th><?= te('cascades.cas.name') ?></th><th><?= te('cascades.cas.chain') ?></th><th><?= te('cascades.col.state') ?></th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($items as $c): ?>
        <tr>
          <td><strong><?= e((string)$c['name']) ?></strong></td>
          <td>
            <?php if ((string)$c['mode'] === 'wahelp'): ?>
              <?= te('cascades.cas.mode_wahelp') ?> · <?= te('cascades.cas.wahelp_name.' . ((string)$c['wahelp_name'] !== '' ? (string)$c['wahelp_name'] : 'default')) ?>
            <?php else: ?>
              <ol class="cascades-chain">
                <?php foreach (CascadeRunner::steps($c) as $s): ?><li><?= e(CascadeRunner::stepLabel($s, $channelMap)) ?></li><?php endforeach; ?>
              </ol>
            <?php endif; ?>
          </td>
          <td><span class="cascades-pill <?= (int)$c['enabled'] === 1 ? 'cascades-st-ok' : 'cascades-st-off' ?>"><?= (int)$c['enabled'] === 1 ? te('cascades.state.active') : te('cascades.state.off') ?></span></td>
          <?php if ($canEdit): ?><td><a class="btn-secondary" href="/cascades?edit=<?= (int)$c['id'] ?>"><?= te('cascades.tpl.change') ?></a></td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php if (!$items): ?><tr><td colspan="<?= $canEdit ? 4 : 3 ?>" class="muted"><?= te('cascades.cas.empty') ?></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <p class="muted"><?= te('cascades.cas.how') ?></p>
</section>

<?php if ($canEdit): ?>
<section class="cascades-card">
  <h2><?= te('cascades.cas.wahelp_title') ?></h2>
  <p class="muted"><?= te('cascades.cas.wahelp_hint') ?></p>
  <?php if ($wahelpCfgError !== ''): ?>
    <div class="flash flash-warn"><?= e($wahelpCfgError) ?></div>
  <?php elseif ($wahelpCfg !== null): ?>
    <?php
      $order = array_map('intval', (array)($wahelpCfg['default'] ?? []));
      $rows = $channels;
      usort($rows, static function (array $a, array $b) use ($order): int {
          $pa = array_search((int)$a['wh_id'], $order, true);
          $pb = array_search((int)$b['wh_id'], $order, true);
          return [$pa === false ? 99 : $pa, (string)$a['name']] <=> [$pb === false ? 99 : $pb, (string)$b['name']];
      });
    ?>
    <form method="post" action="/cascades" class="form-grid" onsubmit="return confirm(<?= tj('cascades.cas.wahelp_confirm') ?>);">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="wahelp_config">
      <div class="table-wrap cascades-wide">
        <table class="data">
          <thead><tr><th><?= te('cascades.cas.in_cascade') ?></th><th><?= te('cascades.cas.position') ?></th><th><?= te('cascades.col.channel') ?></th></tr></thead>
          <tbody>
          <?php foreach ($rows as $c): $pos = array_search((int)$c['wh_id'], $order, true); ?>
            <tr>
              <td><input type="hidden" name="wh_ch[<?= (int)$c['wh_id'] ?>]" value="0"><input type="checkbox" name="wh_ch[<?= (int)$c['wh_id'] ?>]" value="1"<?= $pos !== false ? ' checked' : '' ?>></td>
              <td><input type="number" name="wh_pos[<?= (int)$c['wh_id'] ?>]" value="<?= $pos !== false ? $pos + 1 : '' ?>" min="1" max="99" class="cascades-num"></td>
              <td><?= e((string)$c['name']) ?> <span class="muted">· <?= e(WahelpStore::typeLabel((string)$c['type'])) ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <label class="check cascades-wide"><input type="checkbox" name="last_active" value="1"<?= !empty($wahelpCfg['prioritize_last_active_chat']) ? ' checked' : '' ?>> <?= te('cascades.cas.last_active') ?></label>
      <div class="page-actions">
        <button class="btn-secondary" type="submit"><?= te('cascades.cas.wahelp_save') ?></button>
      </div>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php endif; ?>

<?php if ($ready && empty($edit) && !empty($items)): ?>
<form method="post" action="/cascades" class="form-grid">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="start">
  <label><?= te('cascades.cas.title') ?>
    <select name="id" required>
      <option value="">—</option>
      <?php foreach ($items as $cas): if (empty($cas['enabled'])) continue; ?>
        <option value="<?= (int)$cas['id'] ?>"><?= e($cas['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('cascades.phone') ?><input type="tel" name="phone" required maxlength="32"></label>
  <label><?= te('cascades.text') ?><textarea name="text" maxlength="4000" required></textarea></label>
  <button type="submit" class="btn-primary"><?= te('cascades.send') ?></button>
</form>
<?php endif; ?>
