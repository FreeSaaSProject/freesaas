<?php
declare(strict_types=1);
/** @var array<string,mixed>|null $row */
/** @var bool $is_new */
/** @var bool $secrets_configured */
$row = $row ?? [];
$settingsJson = '';
if (!empty($row['settings']) && is_array($row['settings'])) {
    $settingsJson = (string)json_encode($row['settings'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
?>
<form method="post" class="form-grid form-wide">
  <?= Csrf::field() ?>
  <fieldset>
    <legend><?= te('social.channels.sec.main') ?></legend>
    <label><?= te('social.channels.field.driver') ?>
      <select name="driver">
        <?php foreach (SocialChannelsRepository::DRIVERS as $d): ?>
          <option value="<?= e($d) ?>"<?= (string)($row['driver'] ?? 'manual') === $d ? ' selected' : '' ?>><?= e($d) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('social.channels.field.name') ?>
      <input type="text" name="name" required maxlength="255" value="<?= e((string)($row['name'] ?? '')) ?>">
    </label>
    <label><?= te('social.channels.field.locale') ?>
      <input type="text" name="locale" maxlength="16" value="<?= e((string)($row['locale'] ?? '')) ?>">
    </label>
    <label class="check">
      <input type="checkbox" name="enabled" value="1"<?= !isset($row['enabled']) || !empty($row['enabled']) ? ' checked' : '' ?>>
      <?= te('social.channels.field.enabled') ?>
    </label>
    <label><?= te('social.channels.field.approval_mode') ?>
      <select name="approval_mode">
        <?php foreach (SocialChannelsRepository::APPROVAL_MODES as $m): ?>
          <option value="<?= e($m) ?>"<?= (string)($row['approval_mode'] ?? 'manual_place') === $m ? ' selected' : '' ?>><?= e($m) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('social.channels.field.num') ?>
      <input type="number" name="num" value="<?= (int)($row['num'] ?? 0) ?>">
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('social.channels.sec.settings') ?></legend>
    <label><?= te('social.channels.field.settings_json') ?>
      <textarea name="settings_json" rows="10"><?= e($settingsJson) ?></textarea>
      <span class="field-hint muted"><?= te('social.channels.settings_hint') ?></span>
    </label>
    <label><?= te('social.channels.field.policy_override') ?>
      <textarea name="policy_override" rows="4"><?= e((string)($row['policy_override'] ?? '')) ?></textarea>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('social.channels.field.secrets') ?></legend>
    <p class="muted"><?= $secrets_configured ? te('social.channels.secrets_set') : te('social.channels.secrets_missing') ?></p>
    <label><?= te('social.channels.field.bot_code') ?>
      <input type="text" name="secret_bot_code" autocomplete="off">
    </label>
    <label><?= te('social.channels.field.telegram_token') ?>
      <input type="password" name="secret_telegram_token" autocomplete="new-password" placeholder="********">
    </label>
    <label><?= te('social.channels.field.max_token') ?>
      <input type="password" name="secret_max_token" autocomplete="new-password" placeholder="********">
    </label>
    <label><?= te('social.channels.field.meta_token') ?>
      <input type="password" name="secret_meta_token" autocomplete="new-password" placeholder="********">
    </label>
  </fieldset>

  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/social/channels"><?= te('core.common.cancel') ?></a>
  </div>
</form>
