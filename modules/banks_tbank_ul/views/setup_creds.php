<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $stepId */
?>
<?= BanksUi::wizardSaveOpen($stepId !== '' ? $stepId : 'creds') ?>
  <label><?= te('banks_tbank_ul.settings.access_token') ?>
    <input type="password" name="tbank_ul_access_token" value="" autocomplete="new-password">
    <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'tbank_ul_access_token')) ?></span>
  </label>
  <?= BanksUi::redirectReadonlyHtml('tbank_ul') ?>
  <label><?= te('banks.settings.client_id') ?>
    <input name="tbank_ul_client_id" value="<?= e((string)($cfg['tbank_ul_client_id'] ?? '')) ?>">
  </label>
  <label><?= te('banks.settings.client_secret') ?>
    <input type="password" name="tbank_ul_client_secret" value="" autocomplete="new-password">
    <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'tbank_ul_client_secret')) ?></span>
  </label>
<?= BanksUi::wizardSaveClose() ?>
