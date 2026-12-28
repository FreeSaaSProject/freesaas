<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
?>
<?= BanksUi::settingsFormOpen('tochka') ?>
  <fieldset>
    <legend><?= e(BanksConfig::providerLabel('tochka')) ?></legend>
    <?= BanksConfig::portalLinksHtml('tochka') ?>
    <label class="check">
      <input type="checkbox" name="tochka_sandbox" value="1"<?= ($cfg['tochka_sandbox'] ?? '0') === '1' ? ' checked' : '' ?>>
      <?= te('banks_tochka.settings.sandbox') ?>
    </label>
    <?= BanksUi::oauthCredsFieldsHtml('tochka', $cfg) ?>
  </fieldset>
<?= BanksUi::settingsFormClose() ?>
