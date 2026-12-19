<?php
declare(strict_types=1);
/**
 * @var array<string,mixed> $rules_settings camera or post SETTINGS_JSON decoded
 */
$rs = is_array($rules_settings ?? null) ? $rules_settings : [];
$reaction = VideoReaction::normalize(is_array($rs['reaction'] ?? null) ? $rs['reaction'] : []);
$staffPicker = class_exists('UsersRepository', false) ? UsersRepository::listEnabledStaff() : [];
$isCascade = $reaction['mode'] === VideoReaction::MODE_CASCADE;
$latClass = (string)$reaction['latency_class'];
if ($latClass === '' && (int)$reaction['latency_seconds'] > 0) {
    $latClass = 'custom';
}
?>
<fieldset class="video-reaction">
  <legend><?= te('video.reaction.title') ?></legend>
  <p class="field-help"><?= te('video.reaction.help') ?></p>
  <input type="hidden" name="reaction_form" value="1">

  <div class="form-row">
    <label><?= te('video.reaction.mode') ?>
      <select name="reaction_mode" id="video-reaction-mode">
        <option value="<?= e(VideoReaction::MODE_GROUP) ?>"<?= !$isCascade ? ' selected' : '' ?>><?= te('video.reaction.mode.group') ?></option>
        <option value="<?= e(VideoReaction::MODE_CASCADE) ?>"<?= $isCascade ? ' selected' : '' ?>><?= te('video.reaction.mode.cascade') ?></option>
      </select>
    </label>
    <label><?= te('video.reaction.required_n') ?>
      <input type="number" name="reaction_required_n" min="1" max="16" value="<?= (int)$reaction['required_n'] ?>">
    </label>
  </div>

  <div class="form-row">
    <label><?= te('video.reaction.latency_class') ?>
      <select name="reaction_latency_class">
        <option value=""><?= te('video.reaction.latency_none') ?></option>
        <?php foreach (VideoReaction::LATENCY as $code => $sec): ?>
          <option value="<?= e($code) ?>"<?= $latClass === $code ? ' selected' : '' ?>><?= e($code) ?> · <?= (int)$sec ?>s</option>
        <?php endforeach; ?>
        <option value="custom"<?= $latClass === 'custom' ? ' selected' : '' ?>><?= te('video.reaction.latency_custom') ?></option>
      </select>
    </label>
    <label><?= te('video.reaction.latency_seconds') ?>
      <input type="number" name="reaction_latency_seconds" min="0" max="3600" value="<?= (int)$reaction['latency_seconds'] ?>">
    </label>
  </div>

  <div class="form-row">
    <label class="check">
      <input type="checkbox" name="reaction_auto_clear" value="1"<?= !empty($reaction['auto_clear']) ? ' checked' : '' ?>>
      <?= te('video.reaction.auto_clear') ?>
    </label>
    <label><?= te('video.reaction.clear_seconds') ?>
      <input type="number" name="reaction_clear_seconds" min="1" max="600" value="<?= (int)$reaction['clear_seconds'] ?>">
    </label>
    <label><?= te('video.reaction.blind_after_sec') ?>
      <input type="number" name="reaction_blind_after_sec" min="10" max="3600" value="<?= (int)$reaction['blind_after_sec'] ?>">
    </label>
  </div>

  <div class="form-row">
    <label class="check">
      <input type="checkbox" name="reaction_zone_closed" value="1"<?= !empty($reaction['zone_closed']) ? ' checked' : '' ?>>
      <?= te('video.reaction.zone_closed') ?>
    </label>
    <label class="check">
      <input type="checkbox" name="reaction_presentation" value="1"<?= !empty($reaction['presentation']) ? ' checked' : '' ?>>
      <?= te('video.reaction.presentation') ?>
    </label>
  </div>

  <div class="video-reaction-cascade"<?= $isCascade ? '' : ' hidden' ?> data-cascade-only>
    <p class="field-help"><?= te('video.reaction.cascade_help') ?></p>
    <label><?= te('video.reaction.escalate_after_sec') ?>
      <input type="number" name="reaction_escalate_after_sec" min="10" max="3600" value="<?= (int)$reaction['escalate_after_sec'] ?>">
    </label>
    <?php if ($staffPicker !== []): ?>
      <?php foreach (['l1' => 'video.reaction.recipients.l1', 'l2' => 'video.reaction.recipients.l2', 'observers' => 'video.reaction.recipients.observers', 'tech' => 'video.reaction.recipients.tech'] as $rk => $labelKey): ?>
        <?php $selected = $reaction['recipients'][$rk] ?? []; ?>
        <label><?= te($labelKey) ?>
          <select name="reaction_recipients_<?= e($rk) ?>[]" multiple size="4">
            <?php foreach ($staffPicker as $u): ?>
              <?php $uid = (int)($u['id'] ?? $u['ID'] ?? 0); ?>
              <option value="<?= $uid ?>"<?= in_array($uid, $selected, true) ? ' selected' : '' ?>>
                <?= e((string)($u['name'] ?? $u['NAME'] ?? $u['login'] ?? ('#' . $uid))) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </label>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</fieldset>
<script>
(function () {
  var sel = document.getElementById('video-reaction-mode');
  var box = document.querySelector('[data-cascade-only]');
  if (!sel || !box) return;
  function sync() {
    box.hidden = sel.value !== 'cascade';
  }
  sel.addEventListener('change', sync);
  sync();
})();
</script>
