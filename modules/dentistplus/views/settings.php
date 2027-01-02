<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $message */
/** @var string $error */
$on = static function (string $key) use ($cfg): bool {
    return ($cfg[$key] ?? '0') === '1';
};
$sot = (string)($cfg['appointment_sot'] ?? 'dentistplus');
$transport = (string)($cfg['transport'] ?? 'stub');
$scope = (string)($cfg['data_scope'] ?? 'crm');
?>
<section class="page-head">
  <h1><?= te('dentistplus.settings.title') ?></h1>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide" id="dentistplus-settings">
  <fieldset>
    <legend><?= te('dentistplus.settings.features') ?></legend>
    <input type="hidden" name="pull_enabled" value="0">
    <label class="check"><input type="checkbox" name="pull_enabled" value="1"<?= $on('pull_enabled') ? ' checked' : '' ?>> <?= te('dentistplus.settings.pull_enabled') ?></label>
    <input type="hidden" name="push_enabled" value="0">
    <label class="check"><input type="checkbox" name="push_enabled" value="1"<?= $on('push_enabled') ? ' checked' : '' ?>> <?= te('dentistplus.settings.push_enabled') ?></label>
    <label><?= te('dentistplus.settings.appointment_sot') ?>
      <select name="appointment_sot">
        <option value="dentistplus"<?= $sot === 'dentistplus' ? ' selected' : '' ?>><?= te('dentistplus.settings.sot_dentistplus') ?></option>
        <option value="freesaas"<?= $sot === 'freesaas' ? ' selected' : '' ?>><?= te('dentistplus.settings.sot_freesaas') ?></option>
      </select>
      <span class="muted"><?= te('dentistplus.settings.appointment_sot_help') ?></span>
    </label>
    <label><?= te('dentistplus.settings.data_scope') ?>
      <select name="data_scope" id="dentistplus-data-scope" data-current="<?= e($scope) ?>">
        <option value="crm"<?= $scope === 'crm' ? ' selected' : '' ?>><?= te('dentistplus.settings.scope_crm') ?></option>
        <option value="identity"<?= $scope === 'identity' ? ' selected' : '' ?>><?= te('dentistplus.settings.scope_identity') ?></option>
      </select>
      <span class="muted"><?= te('dentistplus.settings.data_scope_help') ?></span>
    </label>
    <div class="flash flash-warn" id="dentistplus-scope-warn" hidden><?= te('dentistplus.settings.scope_warn') ?></div>
    <div id="dentistplus-scope-confirm-row" hidden>
      <label class="check">
        <input type="checkbox" name="confirm_scope" value="1" id="dentistplus-scope-confirm">
        <?= te('dentistplus.settings.scope_confirm') ?>
      </label>
    </div>
    <label><?= te('dentistplus.settings.transport') ?>
      <select name="transport">
        <option value="stub"<?= $transport === 'stub' ? ' selected' : '' ?>><?= te('dentistplus.settings.transport_stub') ?></option>
        <option value="live"<?= $transport === 'live' ? ' selected' : '' ?>><?= te('dentistplus.settings.transport_live') ?></option>
      </select>
    </label>
    <label><?= te('dentistplus.settings.default_operator_id') ?>
      <input type="number" name="default_operator_id" min="0" value="<?= e((string)($cfg['default_operator_id'] ?? '0')) ?>">
      <span class="muted"><?= te('dentistplus.settings.default_operator_help') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('dentistplus.settings.api') ?></legend>
    <label><?= te('dentistplus.settings.connection_code') ?>
      <input name="connection_code" value="<?= e((string)($cfg['connection_code'] ?? '')) ?>">
      <span class="muted"><?= te('dentistplus.settings.connection_code_help') ?></span>
    </label>
    <label><?= te('dentistplus.settings.api_base_url') ?>
      <input name="api_base_url" value="<?= e((string)($cfg['api_base_url'] ?? '')) ?>">
    </label>
    <label><?= te('dentistplus.settings.api_login') ?>
      <input type="password" name="api_login" value="" autocomplete="new-password">
      <span class="muted"><?= te('dentistplus.settings.secret_keep') ?> — <?= te('dentistplus.settings.current', ['masked' => (string)($cfg['api_login_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('dentistplus.settings.api_password') ?>
      <input type="password" name="api_password" value="" autocomplete="new-password">
      <span class="muted"><?= te('dentistplus.settings.secret_keep') ?> — <?= te('dentistplus.settings.current', ['masked' => (string)($cfg['api_password_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('dentistplus.settings.branch_id') ?>
      <input type="number" name="branch_id" min="0" value="<?= e((string)($cfg['branch_id'] ?? '0')) ?>">
      <span class="muted"><?= te('dentistplus.settings.branch_id_help') ?></span>
    </label>
    <label><?= te('dentistplus.settings.status_id') ?>
      <input type="number" name="status_id" min="0" value="<?= e((string)($cfg['status_id'] ?? '0')) ?>">
      <span class="muted"><?= te('dentistplus.settings.status_id_help') ?></span>
    </label>
    <label><?= te('dentistplus.settings.timeout_sec') ?>
      <input type="number" name="timeout_sec" min="5" max="120" value="<?= e((string)($cfg['timeout_sec'] ?? '30')) ?>">
    </label>
    <label><?= te('dentistplus.settings.worker_token') ?>
      <input type="password" name="worker_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('dentistplus.settings.secret_keep') ?> — <?= te('dentistplus.settings.current', ['masked' => (string)($cfg['worker_token_masked'] ?? '')]) ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('dentistplus.settings.ledger') ?></legend>
    <label><?= te('dentistplus.settings.ledger_account_id') ?>
      <input type="number" name="ledger_account_id" min="0" value="<?= e((string)($cfg['ledger_account_id'] ?? '0')) ?>">
    </label>
    <label><?= te('dentistplus.settings.ledger_type_id') ?>
      <input type="number" name="ledger_type_id" min="0" value="<?= e((string)($cfg['ledger_type_id'] ?? '0')) ?>">
    </label>
    <label><?= te('dentistplus.settings.ledger_refund_type_id') ?>
      <input type="number" name="ledger_refund_type_id" min="0" value="<?= e((string)($cfg['ledger_refund_type_id'] ?? '0')) ?>">
      <span class="muted"><?= te('dentistplus.settings.ledger_help') ?></span>
    </label>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/dentistplus"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<script>
(function () {
  var sel = document.getElementById('dentistplus-data-scope');
  var warn = document.getElementById('dentistplus-scope-warn');
  var row = document.getElementById('dentistplus-scope-confirm-row');
  var box = document.getElementById('dentistplus-scope-confirm');
  if (!sel || !warn || !row || !box) return;
  var rank = { crm: 0, identity: 1 };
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
