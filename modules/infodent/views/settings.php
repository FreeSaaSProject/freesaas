<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $message */
/** @var string $error */
$on = static function (string $key) use ($cfg): bool {
    return ($cfg[$key] ?? '0') === '1';
};
$sot = (string)($cfg['appointment_sot'] ?? 'infodent');
$transport = (string)($cfg['transport'] ?? 'stub');
?>
<section class="page-head">
  <h1><?= te('infodent.settings.title') ?></h1>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide">
  <fieldset>
    <legend><?= te('infodent.settings.features') ?></legend>
    <input type="hidden" name="pull_enabled" value="0">
    <label class="check"><input type="checkbox" name="pull_enabled" value="1"<?= $on('pull_enabled') ? ' checked' : '' ?>> <?= te('infodent.settings.pull_enabled') ?></label>
    <input type="hidden" name="push_enabled" value="0">
    <label class="check"><input type="checkbox" name="push_enabled" value="1"<?= $on('push_enabled') ? ' checked' : '' ?>> <?= te('infodent.settings.push_enabled') ?></label>
    <input type="hidden" name="bi_enabled" value="0">
    <label class="check"><input type="checkbox" name="bi_enabled" value="1"<?= $on('bi_enabled') ? ' checked' : '' ?>> <?= te('infodent.settings.bi_enabled') ?></label>
    <input type="hidden" name="keep_identity" value="0">
    <label class="check"><input type="checkbox" name="keep_identity" value="1"<?= $on('keep_identity') ? ' checked' : '' ?>> <?= te('infodent.settings.keep_identity') ?></label>
    <p class="muted"><?= te('infodent.settings.keep_identity_help') ?></p>
    <input type="hidden" name="keep_clinical" value="0">
    <label class="check"><input type="checkbox" name="keep_clinical" value="1"<?= $on('keep_clinical') ? ' checked' : '' ?>> <?= te('infodent.settings.keep_clinical') ?></label>
    <p class="muted"><?= te('infodent.settings.keep_clinical_help') ?></p>
    <label><?= te('infodent.settings.appointment_sot') ?>
      <select name="appointment_sot">
        <option value="infodent"<?= $sot === 'infodent' ? ' selected' : '' ?>><?= te('infodent.settings.sot_infodent') ?></option>
        <option value="freesaas"<?= $sot === 'freesaas' ? ' selected' : '' ?>><?= te('infodent.settings.sot_freesaas') ?></option>
      </select>
      <span class="muted"><?= te('infodent.settings.appointment_sot_help') ?></span>
    </label>
    <label><?= te('infodent.settings.transport') ?>
      <select name="transport">
        <option value="stub"<?= $transport === 'stub' ? ' selected' : '' ?>><?= te('infodent.settings.transport_stub') ?></option>
        <option value="live"<?= $transport === 'live' ? ' selected' : '' ?>><?= te('infodent.settings.transport_live') ?></option>
      </select>
    </label>
    <label><?= te('infodent.settings.default_operator_id') ?>
      <input type="number" name="default_operator_id" min="0" value="<?= e((string)($cfg['default_operator_id'] ?? '0')) ?>">
      <span class="muted"><?= te('infodent.settings.default_operator_help') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('infodent.settings.api') ?></legend>
    <label><?= te('infodent.settings.clinic_host') ?>
      <input name="clinic_host" value="<?= e((string)($cfg['clinic_host'] ?? '')) ?>">
    </label>
    <label><?= te('infodent.settings.api_xml_url') ?>
      <input name="api_xml_url" value="<?= e((string)($cfg['api_xml_url'] ?? '')) ?>">
    </label>
    <label><?= te('infodent.settings.api_bi_url') ?>
      <input name="api_bi_url" value="<?= e((string)($cfg['api_bi_url'] ?? '')) ?>">
    </label>
    <label><?= te('infodent.settings.cert_path') ?>
      <input name="cert_path" value="<?= e((string)($cfg['cert_path'] ?? '')) ?>">
    </label>
    <label><?= te('infodent.settings.cert_key_path') ?>
      <input name="cert_key_path" value="<?= e((string)($cfg['cert_key_path'] ?? '')) ?>">
    </label>
    <label><?= te('infodent.settings.cert_key_pass') ?>
      <input type="password" name="cert_key_pass" value="" autocomplete="new-password">
      <span class="muted"><?= te('infodent.settings.secret_keep') ?> — <?= te('infodent.settings.current', ['masked' => (string)($cfg['cert_key_pass_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('infodent.settings.timeout_sec') ?>
      <input type="number" name="timeout_sec" min="5" max="120" value="<?= e((string)($cfg['timeout_sec'] ?? '30')) ?>">
    </label>
    <label><?= te('infodent.settings.worker_token') ?>
      <input type="password" name="worker_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('infodent.settings.secret_keep') ?> — <?= te('infodent.settings.current', ['masked' => (string)($cfg['worker_token_masked'] ?? '')]) ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('infodent.settings.ledger') ?></legend>
    <label><?= te('infodent.settings.ledger_account_id') ?>
      <input type="number" name="ledger_account_id" min="0" value="<?= e((string)($cfg['ledger_account_id'] ?? '0')) ?>">
    </label>
    <label><?= te('infodent.settings.ledger_type_id') ?>
      <input type="number" name="ledger_type_id" min="0" value="<?= e((string)($cfg['ledger_type_id'] ?? '0')) ?>">
    </label>
    <label><?= te('infodent.settings.ledger_refund_type_id') ?>
      <input type="number" name="ledger_refund_type_id" min="0" value="<?= e((string)($cfg['ledger_refund_type_id'] ?? '0')) ?>">
      <span class="muted"><?= te('infodent.settings.ledger_help') ?></span>
    </label>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/infodent"><?= te('core.common.cancel') ?></a>
  </div>
</form>
