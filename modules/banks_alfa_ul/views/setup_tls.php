<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $panel */
/** @var string $stepId */
/** @var array<string,array{path?:string,readable?:bool}> $mtls */
$mtls = is_array($mtls ?? null) ? $mtls : [];
?>
<?= BanksUi::wizardSaveOpen($stepId, true) ?>
  <?php if ($panel === 'prod_cert'): ?>
    <label class="check">
      <input type="checkbox" name="alfa_ul_sandbox" value="1">
      <?= te('banks_alfa_ul.settings.sandbox') ?> (<?= te('banks.setup.uncheck_sandbox') ?>)
    </label>
    <label><?= te('banks.settings.client_id') ?>
      <input name="alfa_ul_client_id" value="<?= e((string)($cfg['alfa_ul_client_id'] ?? '')) ?>">
    </label>
    <label><?= te('banks.settings.client_secret') ?>
      <input type="password" name="alfa_ul_client_secret" value="" autocomplete="new-password">
      <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'alfa_ul_client_secret')) ?></span>
    </label>
    <label><?= te('banks_alfa_ul.settings.api_key') ?>
      <input type="password" name="alfa_ul_api_key" value="" autocomplete="new-password">
      <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'alfa_ul_api_key')) ?></span>
    </label>
  <?php endif; ?>
  <?= BanksUi::mtlsFileFieldsHtml('alfa_ul', $mtls, ['cert', 'key']) ?>
<?= BanksUi::wizardSaveClose() ?>
