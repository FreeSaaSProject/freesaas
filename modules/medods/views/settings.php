<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $message */
/** @var string $error */
$on = static function (string $key) use ($cfg): bool {
    return ($cfg[$key] ?? '0') === '1';
};
$sot = (string)($cfg['appointment_sot'] ?? 'medods');
$transport = (string)($cfg['transport'] ?? 'stub');
$scope = (string)($cfg['data_scope'] ?? 'crm');
?>
<section class="page-head">
  <h1><?= te('medods.settings.title') ?></h1>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide" id="medods-settings">
  <fieldset>
    <legend><?= te('medods.settings.features') ?></legend>
    <input type="hidden" name="pull_enabled" value="0">
    <label class="check"><input type="checkbox" name="pull_enabled" value="1"<?= $on('pull_enabled') ? ' checked' : '' ?>> <?= te('medods.settings.pull_enabled') ?></label>
    <input type="hidden" name="push_enabled" value="0">
    <label class="check"><input type="checkbox" name="push_enabled" value="1"<?= $on('push_enabled') ? ' checked' : '' ?>> <?= te('medods.settings.push_enabled') ?></label>
    <label><?= te('medods.settings.appointment_sot') ?>
      <select name="appointment_sot">
        <option value="medods"<?= $sot === 'medods' ? ' selected' : '' ?>><?= te('medods.settings.sot_medods') ?></option>
        <option value="freesaas"<?= $sot === 'freesaas' ? ' selected' : '' ?>><?= te('medods.settings.sot_freesaas') ?></option>
      </select>
      <span class="muted"><?= te('medods.settings.appointment_sot_help') ?></span>
    </label>
    <label><?= te('medods.settings.data_scope') ?>
      <select name="data_scope" id="medods-data-scope" data-current="<?= e($scope) ?>">
        <option value="crm"<?= $scope === 'crm' ? ' selected' : '' ?>><?= te('medods.settings.scope_crm') ?></option>
        <option value="identity"<?= $scope === 'identity' ? ' selected' : '' ?>><?= te('medods.settings.scope_identity') ?></option>
        <option value="clinical"<?= $scope === 'clinical' ? ' selected' : '' ?>><?= te('medods.settings.scope_clinical') ?></option>
      </select>
      <span class="muted"><?= te('medods.settings.data_scope_help') ?></span>
    </label>
    <div class="flash flash-warn" id="medods-scope-warn" hidden><?= te('medods.settings.scope_warn') ?></div>
    <label class="check" id="medods-scope-confirm-row" hidden>
      <input type="checkbox" name="confirm_scope" value="1" id="medods-scope-confirm">
      <?= te('medods.settings.scope_confirm') ?>
    </label>
    <label><?= te('medods.settings.transport') ?>
      <select name="transport">
        <option value="stub"<?= $transport === 'stub' ? ' selected' : '' ?>><?= te('medods.settings.transport_stub') ?></option>
        <option value="live"<?= $transport === 'live' ? ' selected' : '' ?>><?= te('medods.settings.transport_live') ?></option>
      </select>
    </label>
    <label><?= te('medods.settings.default_operator_id') ?>
      <input type="number" name="default_operator_id" min="0" value="<?= e((string)($cfg['default_operator_id'] ?? '0')) ?>">
      <span class="muted"><?= te('medods.settings.default_operator_help') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('medods.settings.api') ?></legend>
    <label><?= te('medods.settings.connection_code') ?>
      <input name="connection_code" value="<?= e((string)($cfg['connection_code'] ?? '')) ?>">
      <span class="muted"><?= te('medods.settings.connection_code_help') ?></span>
    </label>
    <label><?= te('medods.settings.api_base_url') ?>
      <input name="api_base_url" value="<?= e((string)($cfg['api_base_url'] ?? '')) ?>">
    </label>
    <label><?= te('medods.settings.api_identity') ?>
      <input type="password" name="api_identity" value="" autocomplete="new-password">
      <span class="muted"><?= te('medods.settings.secret_keep') ?> — <?= te('medods.settings.current', ['masked' => (string)($cfg['api_identity_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('medods.settings.api_secret') ?>
      <input type="password" name="api_secret" value="" autocomplete="new-password">
      <span class="muted"><?= te('medods.settings.secret_keep') ?> — <?= te('medods.settings.current', ['masked' => (string)($cfg['api_secret_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('medods.settings.clinic_id') ?>
      <input type="number" name="clinic_id" min="0" value="<?= e((string)($cfg['clinic_id'] ?? '0')) ?>">
      <span class="muted"><?= te('medods.settings.clinic_id_help') ?></span>
    </label>
    <label><?= te('medods.settings.appointment_type_id') ?>
      <input type="number" name="appointment_type_id" min="0" value="<?= e((string)($cfg['appointment_type_id'] ?? '0')) ?>">
    </label>
    <label><?= te('medods.settings.appointment_source_id') ?>
      <input type="number" name="appointment_source_id" min="0" value="<?= e((string)($cfg['appointment_source_id'] ?? '0')) ?>">
      <span class="muted"><?= te('medods.settings.appointment_ids_help') ?></span>
    </label>
    <label><?= te('medods.settings.timeout_sec') ?>
      <input type="number" name="timeout_sec" min="5" max="120" value="<?= e((string)($cfg['timeout_sec'] ?? '30')) ?>">
    </label>
    <label><?= te('medods.settings.worker_token') ?>
      <input type="password" name="worker_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('medods.settings.secret_keep') ?> — <?= te('medods.settings.current', ['masked' => (string)($cfg['worker_token_masked'] ?? '')]) ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('medods.settings.ledger') ?></legend>
    <label><?= te('medods.settings.ledger_account_id') ?>
      <input type="number" name="ledger_account_id" min="0" value="<?= e((string)($cfg['ledger_account_id'] ?? '0')) ?>">
    </label>
    <label><?= te('medods.settings.ledger_type_id') ?>
      <input type="number" name="ledger_type_id" min="0" value="<?= e((string)($cfg['ledger_type_id'] ?? '0')) ?>">
    </label>
    <label><?= te('medods.settings.ledger_refund_type_id') ?>
      <input type="number" name="ledger_refund_type_id" min="0" value="<?= e((string)($cfg['ledger_refund_type_id'] ?? '0')) ?>">
      <span class="muted"><?= te('medods.settings.ledger_help') ?></span>
    </label>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/medods"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<script>
(function () {
  var sel = document.getElementById('medods-data-scope');
  var warn = document.getElementById('medods-scope-warn');
  var row = document.getElementById('medods-scope-confirm-row');
  var box = document.getElementById('medods-scope-confirm');
  if (!sel || !warn || !row || !box) return;
  var rank = { crm: 0, identity: 1, clinical: 2 };
  function sync() {
    var cur = sel.getAttribute('data-current') || 'crm';
    var next = sel.value;
    var raise = (rank[next] || 0) > (rank[cur] || 0) && next !== 'crm';
    warn.hidden = !raise;
    row.hidden = !raise;
    box.required = raise;
    if (!raise) box.checked = false;
  }
  sel.addEventListener('change', sync);
  sync();
})();
</script>
