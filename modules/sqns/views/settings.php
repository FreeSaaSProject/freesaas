<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $message */
/** @var string $error */
$on = static function (string $key) use ($cfg): bool {
    return ($cfg[$key] ?? '0') === '1';
};
$sot = (string)($cfg['appointment_sot'] ?? 'sqns');
$transport = (string)($cfg['transport'] ?? 'stub');
$scope = (string)($cfg['data_scope'] ?? 'crm');
?>
<section class="page-head">
  <h1><?= te('sqns.settings.title') ?></h1>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide" id="sqns-settings">
  <fieldset>
    <legend><?= te('sqns.settings.features') ?></legend>
    <input type="hidden" name="pull_enabled" value="0">
    <label class="check"><input type="checkbox" name="pull_enabled" value="1"<?= $on('pull_enabled') ? ' checked' : '' ?>> <?= te('sqns.settings.pull_enabled') ?></label>
    <input type="hidden" name="push_enabled" value="0">
    <label class="check"><input type="checkbox" name="push_enabled" value="1"<?= $on('push_enabled') ? ' checked' : '' ?>> <?= te('sqns.settings.push_enabled') ?></label>
    <label><?= te('sqns.settings.appointment_sot') ?>
      <select name="appointment_sot">
        <option value="sqns"<?= $sot === 'sqns' ? ' selected' : '' ?>><?= te('sqns.settings.sot_sqns') ?></option>
        <option value="freesaas"<?= $sot === 'freesaas' ? ' selected' : '' ?>><?= te('sqns.settings.sot_freesaas') ?></option>
      </select>
      <span class="muted"><?= te('sqns.settings.appointment_sot_help') ?></span>
    </label>
    <label><?= te('sqns.settings.data_scope') ?>
      <select name="data_scope" id="sqns-data-scope" data-current="<?= e($scope) ?>">
        <option value="crm"<?= $scope === 'crm' ? ' selected' : '' ?>><?= te('sqns.settings.scope_crm') ?></option>
        <option value="identity"<?= $scope === 'identity' ? ' selected' : '' ?>><?= te('sqns.settings.scope_identity') ?></option>
      </select>
      <span class="muted"><?= te('sqns.settings.data_scope_help') ?></span>
    </label>
    <div class="flash flash-warn" id="sqns-scope-warn" hidden><?= te('sqns.settings.scope_warn') ?></div>
    <label class="check" id="sqns-scope-confirm-row" hidden>
      <input type="checkbox" name="confirm_scope" value="1" id="sqns-scope-confirm">
      <?= te('sqns.settings.scope_confirm') ?>
    </label>
    <label><?= te('sqns.settings.transport') ?>
      <select name="transport">
        <option value="stub"<?= $transport === 'stub' ? ' selected' : '' ?>><?= te('sqns.settings.transport_stub') ?></option>
        <option value="live"<?= $transport === 'live' ? ' selected' : '' ?>><?= te('sqns.settings.transport_live') ?></option>
      </select>
    </label>
    <label><?= te('sqns.settings.default_operator_id') ?>
      <input type="number" name="default_operator_id" min="0" value="<?= e((string)($cfg['default_operator_id'] ?? '0')) ?>">
      <span class="muted"><?= te('sqns.settings.default_operator_help') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('sqns.settings.api') ?></legend>
    <label><?= te('sqns.settings.connection_code') ?>
      <input name="connection_code" value="<?= e((string)($cfg['connection_code'] ?? '')) ?>">
      <span class="muted"><?= te('sqns.settings.connection_code_help') ?></span>
    </label>
    <label><?= te('sqns.settings.api_base_url') ?>
      <input name="api_base_url" value="<?= e((string)($cfg['api_base_url'] ?? '')) ?>">
    </label>
    <label><?= te('sqns.settings.api_email') ?>
      <input type="password" name="api_email" value="" autocomplete="new-password">
      <span class="muted"><?= te('sqns.settings.secret_keep') ?> — <?= te('sqns.settings.current', ['masked' => (string)($cfg['api_email_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('sqns.settings.api_password') ?>
      <input type="password" name="api_password" value="" autocomplete="new-password">
      <span class="muted"><?= te('sqns.settings.secret_keep') ?> — <?= te('sqns.settings.current', ['masked' => (string)($cfg['api_password_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('sqns.settings.timeout_sec') ?>
      <input type="number" name="timeout_sec" min="5" max="120" value="<?= e((string)($cfg['timeout_sec'] ?? '30')) ?>">
    </label>
    <label><?= te('sqns.settings.worker_token') ?>
      <input type="password" name="worker_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('sqns.settings.secret_keep') ?> — <?= te('sqns.settings.current', ['masked' => (string)($cfg['worker_token_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('sqns.settings.webhook_token') ?>
      <input type="password" name="webhook_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('sqns.settings.webhook_help') ?> — <?= te('sqns.settings.current', ['masked' => (string)($cfg['webhook_token_masked'] ?? '')]) ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('sqns.settings.ledger') ?></legend>
    <label><?= te('sqns.settings.ledger_account_id') ?>
      <input type="number" name="ledger_account_id" min="0" value="<?= e((string)($cfg['ledger_account_id'] ?? '0')) ?>">
    </label>
    <label><?= te('sqns.settings.ledger_type_id') ?>
      <input type="number" name="ledger_type_id" min="0" value="<?= e((string)($cfg['ledger_type_id'] ?? '0')) ?>">
    </label>
    <label><?= te('sqns.settings.ledger_refund_type_id') ?>
      <input type="number" name="ledger_refund_type_id" min="0" value="<?= e((string)($cfg['ledger_refund_type_id'] ?? '0')) ?>">
      <span class="muted"><?= te('sqns.settings.ledger_help') ?></span>
    </label>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/sqns"><?= te('core.common.cancel') ?></a>
  </div>
</form>

<form method="post" class="form-grid" style="margin-top:1.5rem">
  <input type="hidden" name="action" value="register_hooks">
  <p class="muted"><?= te('sqns.settings.register_hooks_help') ?></p>
  <div class="page-actions">
    <button class="btn-secondary" type="submit"><?= te('sqns.settings.register_hooks') ?></button>
  </div>
</form>
<script>
(function () {
  var sel = document.getElementById('sqns-data-scope');
  var warn = document.getElementById('sqns-scope-warn');
  var row = document.getElementById('sqns-scope-confirm-row');
  var box = document.getElementById('sqns-scope-confirm');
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
