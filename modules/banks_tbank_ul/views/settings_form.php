<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
?>
<?= BanksUi::settingsFormOpen('tbank_ul') ?>
  <fieldset>
    <legend><?= e(BanksConfig::providerLabel('tbank_ul')) ?></legend>
    <?= BanksConfig::portalLinksHtml('tbank_ul') ?>
    <p class="muted"><?= te('banks_tbank_ul.settings.hint') ?></p>
    <label><?= te('banks_tbank_ul.settings.access_token') ?>
      <input type="password" name="tbank_ul_access_token" value="" autocomplete="new-password">
      <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'tbank_ul_access_token')) ?></span>
    </label>
    <?= BanksUi::oauthCredsFieldsHtml('tbank_ul', $cfg) ?>
  </fieldset>
<?= BanksUi::settingsFormClose() ?>
