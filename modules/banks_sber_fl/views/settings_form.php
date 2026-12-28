<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
?>
<?= BanksUi::settingsFormOpen('sber_fl') ?>
  <fieldset>
    <legend><?= e(BanksConfig::providerLabel('sber_fl')) ?></legend>
    <?= BanksConfig::portalLinksHtml('sber_fl') ?>
    <p class="muted"><?= te('banks_sber_fl.settings.hint') ?></p>
    <?= BanksUi::oauthCredsFieldsHtml('sber_fl', $cfg) ?>
    <label><?= te('banks.settings.auth_base') ?>
      <input name="sber_fl_auth_base" value="<?= e((string)($cfg['sber_fl_auth_base'] ?? '')) ?>">
    </label>
    <label><?= te('banks.settings.token_url') ?>
      <input name="sber_fl_token_url" value="<?= e((string)($cfg['sber_fl_token_url'] ?? '')) ?>">
    </label>
    <label><?= te('banks.settings.api_base') ?>
      <input name="sber_fl_api_base" value="<?= e((string)($cfg['sber_fl_api_base'] ?? '')) ?>">
    </label>
  </fieldset>
<?= BanksUi::settingsFormClose() ?>
