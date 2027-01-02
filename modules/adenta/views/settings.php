<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $message */
/** @var string $error */
$on = static function (string $key) use ($cfg): bool {
    return ($cfg[$key] ?? '0') === '1';
};
$sot = (string)($cfg['appointment_sot'] ?? 'adenta');
$transport = (string)($cfg['transport'] ?? 'stub');
$scope = (string)($cfg['data_scope'] ?? 'crm');
?>
<section class="page-head">
  <h1><?= te('adenta.settings.title') ?></h1>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide" id="adenta-settings">
  <fieldset>
    <legend><?= te('adenta.settings.features') ?></legend>
    <input type="hidden" name="pull_enabled" value="0">
    <label class="check"><input type="checkbox" name="pull_enabled" value="1"<?= $on('pull_enabled') ? ' checked' : '' ?>> <?= te('adenta.settings.pull_enabled') ?></label>
    <input type="hidden" name="push_enabled" value="0">
    <label class="check"><input type="checkbox" name="push_enabled" value="1"<?= $on('push_enabled') ? ' checked' : '' ?>> <?= te('adenta.settings.push_enabled') ?></label>
    <label><?= te('adenta.settings.appointment_sot') ?>
      <select name="appointment_sot">
        <option value="adenta"<?= $sot === 'adenta' ? ' selected' : '' ?>><?= te('adenta.settings.sot_adenta') ?></option>
        <option value="freesaas"<?= $sot === 'freesaas' ? ' selected' : '' ?>><?= te('adenta.settings.sot_freesaas') ?></option>
      </select>
      <span class="muted"><?= te('adenta.settings.appointment_sot_help') ?></span>
    </label>
    <label><?= te('adenta.settings.data_scope') ?>
      <select name="data_scope" id="adenta-data-scope" data-current="<?= e($scope) ?>">
        <option value="crm"<?= $scope === 'crm' ? ' selected' : '' ?>><?= te('adenta.settings.scope_crm') ?></option>
        <option value="identity"<?= $scope === 'identity' ? ' selected' : '' ?>><?= te('adenta.settings.scope_identity') ?></option>
      </select>
      <span class="muted"><?= te('adenta.settings.data_scope_help') ?></span>
    </label>
    <div class="flash flash-warn" id="adenta-scope-warn" hidden><?= te('adenta.settings.scope_warn') ?></div>
    <div id="adenta-scope-confirm-row" hidden>
      <label class="check">
        <input type="checkbox" name="confirm_scope" value="1" id="adenta-scope-confirm">
        <?= te('adenta.settings.scope_confirm') ?>
      </label>
    </div>
    <label><?= te('adenta.settings.transport') ?>
      <select name="transport">
        <option value="stub"<?= $transport === 'stub' ? ' selected' : '' ?>><?= te('adenta.settings.transport_stub') ?></option>
        <option value="live"<?= $transport === 'live' ? ' selected' : '' ?>><?= te('adenta.settings.transport_live') ?></option>
      </select>
    </label>
    <label><?= te('adenta.settings.default_operator_id') ?>
      <input type="number" name="default_operator_id" min="0" value="<?= e((string)($cfg['default_operator_id'] ?? '0')) ?>">
      <span class="muted"><?= te('adenta.settings.default_operator_help') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('adenta.settings.api') ?></legend>
    <label><?= te('adenta.settings.connection_code') ?>
      <input name="connection_code" value="<?= e((string)($cfg['connection_code'] ?? '')) ?>">
      <span class="muted"><?= te('adenta.settings.connection_code_help') ?></span>
    </label>
    <p class="muted"><?= te('adenta.settings.service_url_help', ['url' => AdentaConfig::serviceUrl()]) ?></p>
    <label><?= te('adenta.settings.integration_key') ?>
      <input type="password" name="integration_key" value="" autocomplete="new-password">
      <span class="muted"><?= te('adenta.settings.secret_keep') ?> — <?= te('adenta.settings.current', ['masked' => (string)($cfg['integration_key_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('adenta.settings.branch_id') ?>
      <input type="number" name="branch_id" min="0" value="<?= e((string)($cfg['branch_id'] ?? '0')) ?>">
      <span class="muted"><?= te('adenta.settings.branch_id_help') ?></span>
    </label>
    <p class="muted"><?= te('adenta.settings.live_http') ?></p>
    <label><?= te('adenta.settings.timeout_sec') ?>
      <input type="number" name="timeout_sec" min="5" max="120" value="<?= e((string)($cfg['timeout_sec'] ?? '30')) ?>">
    </label>
    <label><?= te('adenta.settings.worker_token') ?>
      <input type="password" name="worker_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('adenta.settings.secret_keep') ?> — <?= te('adenta.settings.current', ['masked' => (string)($cfg['worker_token_masked'] ?? '')]) ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('adenta.settings.ledger') ?></legend>
    <label><?= te('adenta.settings.ledger_account_id') ?>
      <input type="number" name="ledger_account_id" min="0" value="<?= e((string)($cfg['ledger_account_id'] ?? '0')) ?>">
    </label>
    <label><?= te('adenta.settings.ledger_type_id') ?>
      <input type="number" name="ledger_type_id" min="0" value="<?= e((string)($cfg['ledger_type_id'] ?? '0')) ?>">
    </label>
    <label><?= te('adenta.settings.ledger_refund_type_id') ?>
      <input type="number" name="ledger_refund_type_id" min="0" value="<?= e((string)($cfg['ledger_refund_type_id'] ?? '0')) ?>">
      <span class="muted"><?= te('adenta.settings.ledger_help') ?></span>
    </label>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/adenta"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<script>
(function () {
  var sel = document.getElementById('adenta-data-scope');
  var warn = document.getElementById('adenta-scope-warn');
  var row = document.getElementById('adenta-scope-confirm-row');
  var box = document.getElementById('adenta-scope-confirm');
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
