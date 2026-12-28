<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $stepId */
?>
<?= BanksUi::wizardSaveOpen($stepId !== '' ? $stepId : 'oauth') ?>
  <label><?= te('banks.settings.client_id') ?>
    <input name="sber_fl_client_id" value="<?= e((string)($cfg['sber_fl_client_id'] ?? '')) ?>">
  </label>
  <label><?= te('banks.settings.client_secret') ?>
    <input type="password" name="sber_fl_client_secret" value="" autocomplete="new-password">
    <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'sber_fl_client_secret')) ?></span>
  </label>
  <label><?= te('banks.settings.auth_base') ?>
    <input name="sber_fl_auth_base" value="<?= e((string)($cfg['sber_fl_auth_base'] ?? '')) ?>">
  </label>
  <label><?= te('banks.settings.token_url') ?>
    <input name="sber_fl_token_url" value="<?= e((string)($cfg['sber_fl_token_url'] ?? '')) ?>">
  </label>
  <label><?= te('banks.settings.api_base') ?>
    <input name="sber_fl_api_base" value="<?= e((string)($cfg['sber_fl_api_base'] ?? '')) ?>">
  </label>
  <?= BanksUi::redirectReadonlyHtml('sber_fl') ?>
<?= BanksUi::wizardSaveClose() ?>
