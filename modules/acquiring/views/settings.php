<?php
declare(strict_types=1);
/** @var string $default_provider */
/** @var bool $allow_client_choice */
/** @var string $currency */
/** @var array<string,mixed> $yk */
/** @var array<string,mixed> $tb */
/** @var int $ledger_account_id */
/** @var int $ledger_type_id */
?>
<h1><?= te('acquiring.settings.title') ?></h1>
<p class="muted"><?= te('acquiring.settings.stub_hint') ?></p>
<form method="post" class="form">
  <?= Csrf::field() ?>
  <label><?= te('acquiring.settings.default') ?>
    <select name="default_provider">
      <option value="yookassa"<?= $default_provider === 'yookassa' ? ' selected' : '' ?>>yookassa</option>
      <option value="tbank"<?= $default_provider === 'tbank' ? ' selected' : '' ?>>tbank</option>
    </select>
  </label>
  <label class="check">
    <input type="checkbox" name="allow_client_choice" value="1"<?= $allow_client_choice ? ' checked' : '' ?>>
    <?= te('acquiring.settings.allow_choice') ?>
  </label>
  <label>Currency
    <input type="text" name="currency" value="<?= e($currency) ?>" maxlength="3">
  </label>

  <fieldset>
    <legend><span class="hub-brand"><?php
      $ykIcon = ModuleIcons::forModule('acquiring');
      foreach ($ykIcon['brands'] ?? [] as $brand) {
          if (($brand['id'] ?? '') === 'yookassa') {
              echo ModuleIcons::html($brand, t('acquiring.brand.yookassa'), 'sm');
              break;
          }
      }
    ?></span> <?= te('acquiring.settings.yookassa') ?></legend>
    <label class="check">
      <input type="checkbox" name="yookassa_enabled" value="1"<?= !empty($yk['enabled']) ? ' checked' : '' ?>>
      <?= te('acquiring.settings.enabled') ?>
    </label>
    <label><?= te('acquiring.settings.shop_id') ?>
      <input type="text" name="yookassa_shop_id" value="<?= e((string)($yk['shop_id'] ?? '')) ?>">
    </label>
    <label><?= te('acquiring.settings.secret') ?>
      <input type="password" name="yookassa_secret_key" value="" autocomplete="new-password" placeholder="••••">
    </label>
  </fieldset>

  <fieldset>
    <legend><span class="hub-brand"><?php
      $tbIcon = ModuleIcons::forModule('acquiring');
      foreach ($tbIcon['brands'] ?? [] as $brand) {
          if (($brand['id'] ?? '') === 'tbank') {
              echo ModuleIcons::html($brand, t('acquiring.brand.tbank'), 'sm');
              break;
          }
      }
    ?></span> <?= te('acquiring.settings.tbank') ?></legend>
    <label class="check">
      <input type="checkbox" name="tbank_enabled" value="1"<?= !empty($tb['enabled']) ? ' checked' : '' ?>>
      <?= te('acquiring.settings.enabled') ?>
    </label>
    <label><?= te('acquiring.settings.terminal_key') ?>
      <input type="text" name="tbank_terminal_key" value="<?= e((string)($tb['terminal_key'] ?? '')) ?>">
    </label>
    <label><?= te('acquiring.settings.password') ?>
      <input type="password" name="tbank_password" value="" autocomplete="new-password" placeholder="••••">
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('acquiring.settings.ledger') ?></legend>
    <label><?= te('acquiring.settings.ledger_account') ?>
      <input type="number" name="ledger_account_id" min="0" value="<?= (int)$ledger_account_id ?>">
    </label>
    <label><?= te('acquiring.settings.ledger_type') ?>
      <input type="number" name="ledger_type_id" min="0" value="<?= (int)$ledger_type_id ?>">
    </label>
    <p class="muted"><?= te('acquiring.settings.ledger_hint') ?></p>
  </fieldset>

  <p><button type="submit" class="btn"><?= te('acquiring.settings.save') ?></button></p>
</form>
