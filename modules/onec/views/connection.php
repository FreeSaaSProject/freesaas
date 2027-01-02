<?php
declare(strict_types=1);
/** @var array<string,mixed> $conn */
/** @var array<string,string> $configs */
/** @var list<array<string,mixed>> $entityRows */
/** @var bool $draft */
/** @var bool $lanBlocked */
/** @var list<array<string,mixed>> $state */
/** @var string $dataMode */
/** @var bool $writable */
/** @var bool $httpApi */
/** @var int $outboxPending */
$id = (int)$conn['id'];
$flash = flash_take();
?>
<?php if ($flash): ?>
  <div class="flash flash-<?= e(($flash['type'] ?? '') === 'ok' ? 'ok' : 'warn') ?>"><?= e_nl((string)$flash['message']) ?></div>
<?php endif; ?>
<p class="muted"><?= te('onec.connection.lede') ?></p>
<?php if ($dataMode === 'pseudonymized'): ?>
  <div class="flash flash-warn"><?= te('onec.mode.pseudo') ?></div>
<?php endif; ?>
<?php if ($draft): ?>
  <div class="flash flash-warn"><?= te('onec.draft_warning') ?></div>
<?php endif; ?>
<?php if ($lanBlocked): ?>
  <div class="flash flash-warn"><?= te('onec.lan_blocked') ?></div>
<?php endif; ?>

<form method="post" action="/onec/connection" class="form-grid">
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="form" value="1">
  <input type="hidden" name="id" value="<?= $id ?>">

  <label><?= te('onec.f.code') ?>
    <input type="text" name="code" value="<?= e((string)$conn['code']) ?>" maxlength="48" pattern="[a-z0-9][a-z0-9_-]{1,47}" required<?= $id > 0 ? ' readonly' : '' ?>>
    <span class="muted"><?= te('onec.f.code_help') ?></span>
  </label>
  <label><?= te('onec.f.name') ?>
    <input type="text" name="name" value="<?= e((string)$conn['name']) ?>" maxlength="191">
  </label>
  <label><?= te('onec.f.config') ?>
    <select name="config_id">
      <option value=""><?= te('onec.f.config_none') ?></option>
      <?php foreach ($configs as $cid => $label): ?>
        <option value="<?= e($cid) ?>"<?= $cid === (string)$conn['config_id'] ? ' selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('onec.f.transport') ?>
    <select name="transport">
      <option value="odata"<?= $conn['transport'] === 'odata' ? ' selected' : '' ?>><?= te('onec.f.transport_odata') ?></option>
      <option value="mock"<?= $conn['transport'] === 'mock' ? ' selected' : '' ?>><?= te('onec.f.transport_mock') ?></option>
    </select>
  </label>
  <label><?= te('onec.f.url') ?>
    <input type="url" name="base_url" value="<?= e((string)$conn['base_url']) ?>" maxlength="500" placeholder="https://host/base/odata/standard.odata">
    <span class="muted"><?= te(trim((string)Config::get('onec', 'allow_http_hosts', '')) !== '' ? 'onec.f.url_help_http' : 'onec.f.url_help') ?></span>
  </label>
  <label><?= te('onec.f.username') ?>
    <input type="text" name="username" value="<?= e((string)$conn['username']) ?>" maxlength="191" autocomplete="off">
    <span class="muted"><?= te('onec.f.username_help') ?></span>
  </label>
  <label><?= te('onec.f.password') ?>
    <input type="password" name="password" value="" autocomplete="new-password" placeholder="<?= !empty($conn['has_password']) ? e(t('onec.f.password_kept')) : '' ?>">
  </label>
  <label class="check"><input type="checkbox" name="pull_enabled" value="1"<?= !empty($conn['pull_enabled']) ? ' checked' : '' ?>> <?= te('onec.f.pull_enabled') ?></label>
  <?php if (!empty($writable) || (string)$conn['config_id'] === ''): ?>
  <label class="check"><input type="checkbox" name="push_enabled" value="1"<?= !empty($conn['push_enabled']) ? ' checked' : '' ?>> <?= te('onec.f.push_enabled') ?></label>
  <label><?= te('onec.f.appointment_sot') ?>
    <select name="appointment_sot">
      <option value="onec"<?= (string)($conn['appointment_sot'] ?? 'onec') !== 'freesaas' ? ' selected' : '' ?>><?= te('onec.f.sot_onec') ?></option>
      <option value="freesaas"<?= (string)($conn['appointment_sot'] ?? '') === 'freesaas' ? ' selected' : '' ?>><?= te('onec.f.sot_freesaas') ?></option>
    </select>
    <span class="muted"><?= te('onec.f.appointment_sot_help') ?></span>
  </label>
  <?php endif; ?>
  <?php if (!empty($httpApi) || (string)$conn['config_id'] === ''): ?>
  <label><?= te('onec.f.clinic_id') ?>
    <input type="text" name="clinic_id" value="<?= e((string)($conn['clinic_id'] ?? '')) ?>" maxlength="64">
    <span class="muted"><?= te('onec.f.clinic_id_help') ?></span>
  </label>
  <label><?= te('onec.f.http_base') ?>
    <input type="url" name="http_base" value="<?= e((string)($conn['http_base'] ?? '')) ?>" maxlength="500" placeholder="https://host/base">
    <span class="muted"><?= te('onec.f.http_base_help') ?></span>
  </label>
  <label><?= te('onec.f.api_token') ?>
    <input type="password" name="api_token" value="" autocomplete="new-password" placeholder="<?= !empty($conn['has_api_token']) ? e(t('onec.f.password_kept')) : '' ?>">
    <span class="muted"><?= te('onec.f.api_token_help') ?></span>
  </label>
  <?php endif; ?>
  <label class="check"><input type="checkbox" name="allow_private" value="1"<?= !empty($conn['allow_private']) ? ' checked' : '' ?>> <?= te('onec.f.allow_private') ?></label>
  <label><?= te('onec.f.page_size') ?>
    <input type="number" name="page_size" value="<?= (int)$conn['page_size'] ?>" min="10" max="1000">
  </label>

  <?php if ($entityRows !== []): ?>
  <fieldset>
    <legend><?= te('onec.f.entities') ?></legend>
    <input type="hidden" name="entities_set" value="1">
    <?php foreach ($entityRows as $row): ?>
      <label class="check">
        <input type="checkbox" name="entities[]" value="<?= e((string)$row['id']) ?>"<?= $row['enabled'] ? ' checked' : '' ?>>
        <code><?= e((string)$row['id']) ?></code> → <?= e((string)$row['sink']) ?>
        <span class="muted"><?= e((string)$row['set']) ?><?= $row['cash'] === 'in' ? ' · ' . te('onec.f.cash_in') : ($row['cash'] === 'out' ? ' · ' . te('onec.f.cash_out') : ($row['cash'] === 'refund' ? ' · ' . te('onec.f.cash_refund') : '')) ?></span>
      </label>
    <?php endforeach; ?>
  </fieldset>
  <fieldset>
    <legend><?= te('onec.f.ledger') ?></legend>
    <p class="muted"><?= te('onec.f.ledger_help') ?></p>
    <label><?= te('onec.f.ledger_account') ?> <input type="number" name="ledger_account_id" value="<?= (int)$conn['ledger_account_id'] ?>" min="0"></label>
    <label><?= te('onec.f.ledger_account_out') ?> <input type="number" name="ledger_account_out_id" value="<?= (int)($conn['ledger_account_out_id'] ?? 0) ?>" min="0"></label>
    <label><?= te('onec.f.ledger_type_in') ?> <input type="number" name="ledger_type_in" value="<?= (int)$conn['ledger_type_in'] ?>" min="0"></label>
    <label><?= te('onec.f.ledger_type_out') ?> <input type="number" name="ledger_type_out" value="<?= (int)$conn['ledger_type_out'] ?>" min="0"></label>
    <label><?= te('onec.f.ledger_type_refund') ?> <input type="number" name="ledger_type_refund" value="<?= (int)$conn['ledger_type_refund'] ?>" min="0"></label>
  </fieldset>
  <?php endif; ?>

  <label class="check"><input type="checkbox" name="enabled" value="1"<?= !empty($conn['enabled']) ? ' checked' : '' ?>> <?= te('onec.f.enabled') ?></label>
  <div class="page-actions"><button type="submit" class="btn-primary"><?= te('onec.save') ?></button></div>
</form>

<?php if ($id > 0): ?>
  <form method="post" action="/onec/connection" class="page-actions">
    <input type="hidden" name="id" value="<?= $id ?>">
    <button type="submit" name="action" value="test" class="btn-secondary"><?= te('onec.test') ?></button>
    <button type="submit" name="action" value="reset_state" class="btn-secondary" onclick="return confirm(<?= tj('onec.reset_confirm') ?>)"><?= te('onec.reset') ?></button>
    <?php if (!empty($conn['push_enabled'])): ?>
    <button type="submit" name="action" value="flush_outbox" class="btn-secondary"><?= te('onec.outbox.flush') ?><?= $outboxPending > 0 ? ' (' . (int)$outboxPending . ')' : '' ?></button>
    <?php endif; ?>
  </form>
  <?= EntityDelete::form('onec_connections', $id) ?>

  <?php if ($state !== []): ?>
  <h2><?= te('onec.state') ?></h2>
  <div class="table-wrap">
    <table class="data">
      <thead><tr><th><?= te('onec.col.entity') ?></th><th><?= te('onec.col.cursor') ?></th><th><?= te('onec.col.last_ok') ?></th><th><?= te('onec.col.error') ?></th></tr></thead>
      <tbody>
      <?php foreach ($state as $s): ?>
        <tr>
          <td><code><?= e((string)$s['entity']) ?></code></td>
          <td class="muted"><?= e((string)($s['cursor']['after'] ?? '')) ?><?= (int)($s['cursor']['skip'] ?? 0) > 0 ? ' +' . (int)$s['cursor']['skip'] : '' ?></td>
          <td><?= (int)$s['last_ok_at'] > 0 ? e(date('Y-m-d H:i', (int)$s['last_ok_at'])) : '—' ?></td>
          <td class="muted"><?= e((string)$s['last_error']) ?><?php
            $pay = (array)(($s['stats']['last'] ?? []));
            $bits = [];
            foreach (['pay_cash' => 'onec.pay.cash', 'pay_card' => 'onec.pay.card', 'pay_certificate' => 'onec.pay.certificate', 'pay_company' => 'onec.pay.company', 'pay_other' => 'onec.pay.other'] as $key => $label) {
                if (isset($pay[$key]) && (float)$pay[$key] != 0.0) {
                    $bits[] = t($label) . ' ' . (string)$pay[$key];
                }
            }
            echo $bits !== [] ? '<br>' . e(implode(' · ', $bits)) : '';
          ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
<?php endif; ?>
