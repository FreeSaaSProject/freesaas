<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $message */
/** @var string $error */
$on = static function (string $key) use ($cfg): bool {
    return ($cfg[$key] ?? '0') === '1';
};
$sot = (string)($cfg['appointment_sot'] ?? 'archimed');
$transport = (string)($cfg['transport'] ?? 'stub');
$scope = (string)($cfg['data_scope'] ?? 'crm');
?>
<section class="page-head">
  <h1><?= te('archimed.settings.title') ?></h1>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide" id="archimed-settings">
  <fieldset>
    <legend><?= te('archimed.settings.features') ?></legend>
    <input type="hidden" name="pull_enabled" value="0">
    <label class="check"><input type="checkbox" name="pull_enabled" value="1"<?= $on('pull_enabled') ? ' checked' : '' ?>> <?= te('archimed.settings.pull_enabled') ?></label>
    <input type="hidden" name="push_enabled" value="0">
    <label class="check"><input type="checkbox" name="push_enabled" value="1"<?= $on('push_enabled') ? ' checked' : '' ?>> <?= te('archimed.settings.push_enabled') ?></label>
    <label><?= te('archimed.settings.appointment_sot') ?>
      <select name="appointment_sot">
        <option value="archimed"<?= $sot === 'archimed' ? ' selected' : '' ?>><?= te('archimed.settings.sot_archimed') ?></option>
        <option value="freesaas"<?= $sot === 'freesaas' ? ' selected' : '' ?>><?= te('archimed.settings.sot_freesaas') ?></option>
      </select>
      <span class="muted"><?= te('archimed.settings.appointment_sot_help') ?></span>
    </label>
    <label><?= te('archimed.settings.data_scope') ?>
      <select name="data_scope" id="archimed-data-scope" data-current="<?= e($scope) ?>">
        <option value="crm"<?= $scope === 'crm' ? ' selected' : '' ?>><?= te('archimed.settings.scope_crm') ?></option>
        <option value="identity"<?= $scope === 'identity' ? ' selected' : '' ?>><?= te('archimed.settings.scope_identity') ?></option>
        <option value="clinical"<?= $scope === 'clinical' ? ' selected' : '' ?>><?= te('archimed.settings.scope_clinical') ?></option>
      </select>
      <span class="muted"><?= te('archimed.settings.data_scope_help') ?></span>
    </label>
    <div class="flash flash-warn" id="archimed-scope-warn" hidden><?= te('archimed.settings.scope_warn') ?></div>
    <label class="check" id="archimed-scope-confirm-row" hidden>
      <input type="checkbox" name="confirm_scope" value="1" id="archimed-scope-confirm">
      <?= te('archimed.settings.scope_confirm') ?>
    </label>
    <label><?= te('archimed.settings.transport') ?>
      <select name="transport">
        <option value="stub"<?= $transport === 'stub' ? ' selected' : '' ?>><?= te('archimed.settings.transport_stub') ?></option>
        <option value="live"<?= $transport === 'live' ? ' selected' : '' ?>><?= te('archimed.settings.transport_live') ?></option>
      </select>
    </label>
    <label><?= te('archimed.settings.default_operator_id') ?>
      <input type="number" name="default_operator_id" min="0" value="<?= e((string)($cfg['default_operator_id'] ?? '0')) ?>">
      <span class="muted"><?= te('archimed.settings.default_operator_help') ?></span>
    </label>
    <label><?= te('archimed.settings.delete_reason_id') ?>
      <input type="number" name="delete_reason_id" min="1" value="<?= e((string)($cfg['delete_reason_id'] ?? '1')) ?>">
      <span class="muted"><?= te('archimed.settings.delete_reason_help') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('archimed.settings.api') ?></legend>
    <label><?= te('archimed.settings.connection_code') ?>
      <input name="connection_code" value="<?= e((string)($cfg['connection_code'] ?? '')) ?>">
      <span class="muted"><?= te('archimed.settings.connection_code_help') ?></span>
    </label>
    <label><?= te('archimed.settings.api_base_url') ?>
      <input name="api_base_url" value="<?= e((string)($cfg['api_base_url'] ?? '')) ?>">
    </label>
    <label><?= te('archimed.settings.api_id') ?>
      <input type="password" name="api_id" value="" autocomplete="new-password">
      <span class="muted"><?= te('archimed.settings.secret_keep') ?> — <?= te('archimed.settings.current', ['masked' => (string)($cfg['api_id_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('archimed.settings.api_secret') ?>
      <input type="password" name="api_secret" value="" autocomplete="new-password">
      <span class="muted"><?= te('archimed.settings.secret_keep') ?> — <?= te('archimed.settings.current', ['masked' => (string)($cfg['api_secret_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('archimed.settings.api_user_id') ?>
      <input type="number" name="api_user_id" min="0" value="<?= e((string)($cfg['api_user_id'] ?? '0')) ?>">
    </label>
    <label><?= te('archimed.settings.timeout_sec') ?>
      <input type="number" name="timeout_sec" min="5" max="120" value="<?= e((string)($cfg['timeout_sec'] ?? '30')) ?>">
    </label>
    <label><?= te('archimed.settings.worker_token') ?>
      <input type="password" name="worker_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('archimed.settings.secret_keep') ?> — <?= te('archimed.settings.current', ['masked' => (string)($cfg['worker_token_masked'] ?? '')]) ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('archimed.settings.ledger') ?></legend>
    <label><?= te('archimed.settings.ledger_account_id') ?>
      <input type="number" name="ledger_account_id" min="0" value="<?= e((string)($cfg['ledger_account_id'] ?? '0')) ?>">
    </label>
    <label><?= te('archimed.settings.ledger_type_id') ?>
      <input type="number" name="ledger_type_id" min="0" value="<?= e((string)($cfg['ledger_type_id'] ?? '0')) ?>">
    </label>
    <label><?= te('archimed.settings.ledger_refund_type_id') ?>
      <input type="number" name="ledger_refund_type_id" min="0" value="<?= e((string)($cfg['ledger_refund_type_id'] ?? '0')) ?>">
      <span class="muted"><?= te('archimed.settings.ledger_help') ?></span>
    </label>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/archimed"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<script>
(function () {
  var sel = document.getElementById('archimed-data-scope');
  var warn = document.getElementById('archimed-scope-warn');
  var row = document.getElementById('archimed-scope-confirm-row');
  var box = document.getElementById('archimed-scope-confirm');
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
