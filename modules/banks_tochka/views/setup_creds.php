<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $stepId */
?>
<?= BanksUi::wizardSaveOpen($stepId !== '' ? $stepId : 'sandbox_or_oauth') ?>
  <label class="check">
    <input type="checkbox" name="tochka_sandbox" value="1"<?= ($cfg['tochka_sandbox'] ?? '0') === '1' ? ' checked' : '' ?>>
    <?= te('banks_tochka.settings.sandbox') ?>
  </label>
  <?= BanksUi::redirectReadonlyHtml('tochka') ?>
  <label><?= te('banks.settings.client_id') ?>
    <input name="tochka_client_id" value="<?= e((string)($cfg['tochka_client_id'] ?? '')) ?>">
  </label>
  <label><?= te('banks.settings.client_secret') ?>
    <input type="password" name="tochka_client_secret" value="" autocomplete="new-password">
    <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'tochka_client_secret')) ?></span>
  </label>
<?= BanksUi::wizardSaveClose() ?>
