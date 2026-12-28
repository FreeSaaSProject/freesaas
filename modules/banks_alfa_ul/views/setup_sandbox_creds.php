<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var array{ip?:string} $egress */
$egressIp = trim((string)($egress['ip'] ?? ''));
?>
<form method="post" class="form-grid">
  <input type="hidden" name="wizard_action" value="save_step">
  <input type="hidden" name="step_id" value="sandbox_creds">
  <label class="check">
    <input type="checkbox" name="alfa_ul_sandbox" value="1"<?= ($cfg['alfa_ul_sandbox'] ?? '0') === '1' ? ' checked' : '' ?>>
    <?= te('banks_alfa_ul.settings.sandbox') ?>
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
    <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'alfa_ul_api_key')) ?> — <?= te('banks_alfa_ul.settings.api_key_hint') ?></span>
  </label>
  <p class="muted"><?= te('banks_alfa_ul.settings.api_key_issue') ?></p>
  <label><?= te('banks.settings.egress_ip') ?>
    <input type="text" readonly value="<?= e($egressIp !== '' ? $egressIp : '—') ?>" onclick="this.select()">
  </label>
  <?= BanksUi::redirectReadonlyHtml('alfa_ul') ?>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('core.common.save') ?></button>
    <button type="submit" class="btn-secondary" formaction="/banks/settings/probe" formmethod="post" name="provider" value="alfa_ul"><?= te('banks.probe.button') ?></button>
  </div>
</form>
