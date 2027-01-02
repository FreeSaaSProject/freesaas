<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $message */
/** @var string $error */
$on = static function (string $key) use ($cfg): bool {
    return ($cfg[$key] ?? '0') === '1';
};
$sot = (string)($cfg['appointment_sot'] ?? 'dentalpro');
$transport = (string)($cfg['transport'] ?? 'stub');
$scope = (string)($cfg['data_scope'] ?? 'crm');
?>
<section class="page-head">
  <h1><?= te('dentalpro.settings.title') ?></h1>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide" id="dentalpro-settings">
  <fieldset>
    <legend><?= te('dentalpro.settings.features') ?></legend>
    <input type="hidden" name="pull_enabled" value="0">
    <label class="check"><input type="checkbox" name="pull_enabled" value="1"<?= $on('pull_enabled') ? ' checked' : '' ?>> <?= te('dentalpro.settings.pull_enabled') ?></label>
    <input type="hidden" name="push_enabled" value="0">
    <label class="check"><input type="checkbox" name="push_enabled" value="1"<?= $on('push_enabled') ? ' checked' : '' ?>> <?= te('dentalpro.settings.push_enabled') ?></label>
    <label><?= te('dentalpro.settings.appointment_sot') ?>
      <select name="appointment_sot">
        <option value="dentalpro"<?= $sot === 'dentalpro' ? ' selected' : '' ?>><?= te('dentalpro.settings.sot_dentalpro') ?></option>
        <option value="freesaas"<?= $sot === 'freesaas' ? ' selected' : '' ?>><?= te('dentalpro.settings.sot_freesaas') ?></option>
      </select>
      <span class="muted"><?= te('dentalpro.settings.appointment_sot_help') ?></span>
    </label>
    <label><?= te('dentalpro.settings.data_scope') ?>
      <select name="data_scope" id="dentalpro-data-scope" data-current="<?= e($scope) ?>">
        <option value="crm"<?= $scope === 'crm' ? ' selected' : '' ?>><?= te('dentalpro.settings.scope_crm') ?></option>
        <option value="identity"<?= $scope === 'identity' ? ' selected' : '' ?>><?= te('dentalpro.settings.scope_identity') ?></option>
      </select>
      <span class="muted"><?= te('dentalpro.settings.data_scope_help') ?></span>
    </label>
    <div class="flash flash-warn" id="dentalpro-scope-warn" hidden><?= te('dentalpro.settings.scope_warn') ?></div>
    <div id="dentalpro-scope-confirm-row" hidden>
      <label class="check">
        <input type="checkbox" name="confirm_scope" value="1" id="dentalpro-scope-confirm">
        <?= te('dentalpro.settings.scope_confirm') ?>
      </label>
    </div>
    <label><?= te('dentalpro.settings.transport') ?>
      <select name="transport">
        <option value="stub"<?= $transport === 'stub' ? ' selected' : '' ?>><?= te('dentalpro.settings.transport_stub') ?></option>
        <option value="live"<?= $transport === 'live' ? ' selected' : '' ?>><?= te('dentalpro.settings.transport_live') ?></option>
      </select>
    </label>
    <label><?= te('dentalpro.settings.default_operator_id') ?>
      <input type="number" name="default_operator_id" min="0" value="<?= e((string)($cfg['default_operator_id'] ?? '0')) ?>">
      <span class="muted"><?= te('dentalpro.settings.default_operator_help') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('dentalpro.settings.api') ?></legend>
    <label><?= te('dentalpro.settings.connection_code') ?>
      <input name="connection_code" value="<?= e((string)($cfg['connection_code'] ?? '')) ?>">
      <span class="muted"><?= te('dentalpro.settings.connection_code_help') ?></span>
    </label>
    <label><?= te('dentalpro.settings.api_base_url') ?>
      <input name="api_base_url" value="<?= e((string)($cfg['api_base_url'] ?? '')) ?>">
      <span class="muted"><?= te('dentalpro.settings.api_base_url_help') ?></span>
    </label>
    <label><?= te('dentalpro.settings.api_token') ?>
      <input type="password" name="api_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('dentalpro.settings.secret_keep') ?> — <?= te('dentalpro.settings.current', ['masked' => (string)($cfg['api_token_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('dentalpro.settings.api_secret') ?>
      <input type="password" name="api_secret" value="" autocomplete="new-password">
      <span class="muted"><?= te('dentalpro.settings.secret_keep') ?> — <?= te('dentalpro.settings.current', ['masked' => (string)($cfg['api_secret_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('dentalpro.settings.branch_id') ?>
      <input type="number" name="branch_id" min="0" value="<?= e((string)($cfg['branch_id'] ?? '0')) ?>">
      <span class="muted"><?= te('dentalpro.settings.branch_id_help') ?></span>
    </label>
    <p class="muted"><?= te('dentalpro.settings.live_draft') ?></p>
    <label><?= te('dentalpro.settings.timeout_sec') ?>
      <input type="number" name="timeout_sec" min="5" max="120" value="<?= e((string)($cfg['timeout_sec'] ?? '30')) ?>">
    </label>
    <label><?= te('dentalpro.settings.worker_token') ?>
      <input type="password" name="worker_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('dentalpro.settings.secret_keep') ?> — <?= te('dentalpro.settings.current', ['masked' => (string)($cfg['worker_token_masked'] ?? '')]) ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('dentalpro.settings.ledger') ?></legend>
    <label><?= te('dentalpro.settings.ledger_account_id') ?>
      <input type="number" name="ledger_account_id" min="0" value="<?= e((string)($cfg['ledger_account_id'] ?? '0')) ?>">
    </label>
    <label><?= te('dentalpro.settings.ledger_type_id') ?>
      <input type="number" name="ledger_type_id" min="0" value="<?= e((string)($cfg['ledger_type_id'] ?? '0')) ?>">
    </label>
    <label><?= te('dentalpro.settings.ledger_refund_type_id') ?>
      <input type="number" name="ledger_refund_type_id" min="0" value="<?= e((string)($cfg['ledger_refund_type_id'] ?? '0')) ?>">
      <span class="muted"><?= te('dentalpro.settings.ledger_help') ?></span>
    </label>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/dentalpro"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<script>
(function () {
  var sel = document.getElementById('dentalpro-data-scope');
  var warn = document.getElementById('dentalpro-scope-warn');
  var row = document.getElementById('dentalpro-scope-confirm-row');
  var box = document.getElementById('dentalpro-scope-confirm');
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
