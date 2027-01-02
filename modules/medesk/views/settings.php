<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var string $message */
/** @var string $error */
$on = static function (string $key) use ($cfg): bool {
    return ($cfg[$key] ?? '0') === '1';
};
$sot = (string)($cfg['appointment_sot'] ?? 'medesk');
$transport = (string)($cfg['transport'] ?? 'stub');
$scope = (string)($cfg['data_scope'] ?? 'crm');
?>
<section class="page-head">
  <h1><?= te('medesk.settings.title') ?></h1>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide" id="medesk-settings">
  <fieldset>
    <legend><?= te('medesk.settings.features') ?></legend>
    <input type="hidden" name="pull_enabled" value="0">
    <label class="check"><input type="checkbox" name="pull_enabled" value="1"<?= $on('pull_enabled') ? ' checked' : '' ?>> <?= te('medesk.settings.pull_enabled') ?></label>
    <input type="hidden" name="push_enabled" value="0">
    <label class="check"><input type="checkbox" name="push_enabled" value="1"<?= $on('push_enabled') ? ' checked' : '' ?>> <?= te('medesk.settings.push_enabled') ?></label>
    <label><?= te('medesk.settings.appointment_sot') ?>
      <select name="appointment_sot">
        <option value="medesk"<?= $sot === 'medesk' ? ' selected' : '' ?>><?= te('medesk.settings.sot_medesk') ?></option>
        <option value="freesaas"<?= $sot === 'freesaas' ? ' selected' : '' ?>><?= te('medesk.settings.sot_freesaas') ?></option>
      </select>
      <span class="muted"><?= te('medesk.settings.appointment_sot_help') ?></span>
    </label>
    <label><?= te('medesk.settings.data_scope') ?>
      <select name="data_scope" id="medesk-data-scope" data-current="<?= e($scope) ?>">
        <option value="crm"<?= $scope === 'crm' ? ' selected' : '' ?>><?= te('medesk.settings.scope_crm') ?></option>
        <option value="identity"<?= $scope === 'identity' ? ' selected' : '' ?>><?= te('medesk.settings.scope_identity') ?></option>
      </select>
      <span class="muted"><?= te('medesk.settings.data_scope_help') ?></span>
    </label>
    <div class="flash flash-warn" id="medesk-scope-warn" hidden><?= te('medesk.settings.scope_warn') ?></div>
    <div id="medesk-scope-confirm-row" hidden>
      <label class="check">
        <input type="checkbox" name="confirm_scope" value="1" id="medesk-scope-confirm">
        <?= te('medesk.settings.scope_confirm') ?>
      </label>
    </div>
    <label><?= te('medesk.settings.transport') ?>
      <select name="transport">
        <option value="stub"<?= $transport === 'stub' ? ' selected' : '' ?>><?= te('medesk.settings.transport_stub') ?></option>
        <option value="live"<?= $transport === 'live' ? ' selected' : '' ?>><?= te('medesk.settings.transport_live') ?></option>
      </select>
    </label>
    <label><?= te('medesk.settings.default_operator_id') ?>
      <input type="number" name="default_operator_id" min="0" value="<?= e((string)($cfg['default_operator_id'] ?? '0')) ?>">
      <span class="muted"><?= te('medesk.settings.default_operator_help') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('medesk.settings.api') ?></legend>
    <label><?= te('medesk.settings.connection_code') ?>
      <input name="connection_code" value="<?= e((string)($cfg['connection_code'] ?? '')) ?>">
      <span class="muted"><?= te('medesk.settings.connection_code_help') ?></span>
    </label>
    <label><?= te('medesk.settings.api_base_url') ?>
      <input name="api_base_url" value="<?= e((string)($cfg['api_base_url'] ?? '')) ?>">
      <span class="muted"><?= te('medesk.settings.api_base_url_help') ?></span>
    </label>
    <label><?= te('medesk.settings.api_token') ?>
      <input type="password" name="api_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('medesk.settings.secret_keep') ?> — <?= te('medesk.settings.current', ['masked' => (string)($cfg['api_token_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('medesk.settings.api_secret') ?>
      <input type="password" name="api_secret" value="" autocomplete="new-password">
      <span class="muted"><?= te('medesk.settings.secret_keep') ?> — <?= te('medesk.settings.current', ['masked' => (string)($cfg['api_secret_masked'] ?? '')]) ?></span>
    </label>
    <label><?= te('medesk.settings.branch_id') ?>
      <input type="number" name="branch_id" min="0" value="<?= e((string)($cfg['branch_id'] ?? '0')) ?>">
      <span class="muted"><?= te('medesk.settings.branch_id_help') ?></span>
    </label>
    <p class="muted"><?= te('medesk.settings.live_draft') ?></p>
    <label><?= te('medesk.settings.timeout_sec') ?>
      <input type="number" name="timeout_sec" min="5" max="120" value="<?= e((string)($cfg['timeout_sec'] ?? '30')) ?>">
    </label>
    <label><?= te('medesk.settings.worker_token') ?>
      <input type="password" name="worker_token" value="" autocomplete="new-password">
      <span class="muted"><?= te('medesk.settings.secret_keep') ?> — <?= te('medesk.settings.current', ['masked' => (string)($cfg['worker_token_masked'] ?? '')]) ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('medesk.settings.ledger') ?></legend>
    <label><?= te('medesk.settings.ledger_account_id') ?>
      <input type="number" name="ledger_account_id" min="0" value="<?= e((string)($cfg['ledger_account_id'] ?? '0')) ?>">
    </label>
    <label><?= te('medesk.settings.ledger_type_id') ?>
      <input type="number" name="ledger_type_id" min="0" value="<?= e((string)($cfg['ledger_type_id'] ?? '0')) ?>">
    </label>
    <label><?= te('medesk.settings.ledger_refund_type_id') ?>
      <input type="number" name="ledger_refund_type_id" min="0" value="<?= e((string)($cfg['ledger_refund_type_id'] ?? '0')) ?>">
      <span class="muted"><?= te('medesk.settings.ledger_help') ?></span>
    </label>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/medesk"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<script>
(function () {
  var sel = document.getElementById('medesk-data-scope');
  var warn = document.getElementById('medesk-scope-warn');
  var row = document.getElementById('medesk-scope-confirm-row');
  var box = document.getElementById('medesk-scope-confirm');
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
