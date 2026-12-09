<?php
declare(strict_types=1);
/** @var string $storage_root */
/** @var string $public_base_url */
/** @var string $meta_app_id */
/** @var bool $meta_app_secret_set */
/** @var bool $meta_access_token_set */
?>
<form method="post" class="form-grid form-wide">
  <?= Csrf::field() ?>
  <fieldset>
    <legend><?= te('social.settings.sec.storage') ?></legend>
    <label><?= te('social.settings.storage_root') ?>
      <input type="text" name="storage_root" value="<?= e($storage_root) ?>">
    </label>
    <label><?= te('social.settings.public_base_url') ?>
      <input type="url" name="public_base_url" value="<?= e($public_base_url) ?>" placeholder="https://example.com">
    </label>
  </fieldset>
  <fieldset>
    <legend><?= te('social.settings.sec.meta') ?></legend>
    <p class="muted"><?= te('social.settings.meta_hint') ?></p>
    <label><?= te('social.settings.meta_app_id') ?>
      <input type="text" name="meta_app_id" value="<?= e($meta_app_id) ?>" autocomplete="off">
    </label>
    <label><?= te('social.settings.meta_app_secret') ?>
      <input type="password" name="meta_app_secret" autocomplete="new-password" placeholder="<?= $meta_app_secret_set ? '********' : '' ?>">
    </label>
    <label><?= te('social.settings.meta_access_token') ?>
      <input type="password" name="meta_access_token" autocomplete="new-password" placeholder="<?= $meta_access_token_set ? '********' : '' ?>">
    </label>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('core.common.save') ?></button>
  </div>
</form>
