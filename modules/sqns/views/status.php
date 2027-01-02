<?php
declare(strict_types=1);
/** @var array<string,mixed> $payload */
$maps = is_array($payload['map_counts'] ?? null) ? $payload['map_counts'] : [];
$jobs = is_array($payload['jobs'] ?? null) ? $payload['jobs'] : [];
$sot = (string)($payload['appointment_sot'] ?? 'sqns');
?>
<section class="page-head">
  <h1><?= te('sqns.status.title') ?></h1>
  <p class="muted"><?= te('sqns.status.lede') ?></p>
</section>

<?php if ($sot === 'sqns'): ?>
  <div class="flash flash-warn"><?= te('sqns.status.sot_sqns_hint') ?></div>
<?php else: ?>
  <div class="flash flash-ok"><?= te('sqns.status.sot_freesaas_hint') ?></div>
<?php endif; ?>

<?php if (!empty($payload['pseudonymized'])): ?>
  <div class="flash flash-warn"><?= te('sqns.status.pseudonymized') ?></div>
<?php endif; ?>

<dl class="kv-list">
  <dt><?= te('sqns.status.transport') ?></dt>
  <dd><code><?= e((string)($payload['transport'] ?? '')) ?></code></dd>
  <dt><?= te('sqns.status.connection') ?></dt>
  <dd><?= e((string)($payload['connection_code'] ?? '')) ?></dd>
  <dt><?= te('sqns.status.pull') ?></dt>
  <dd><?= !empty($payload['pull_enabled']) ? te('sqns.status.on') : te('sqns.status.off') ?></dd>
  <dt><?= te('sqns.status.push') ?></dt>
  <dd><?= !empty($payload['push_enabled']) ? te('sqns.status.on') : te('sqns.status.off') ?></dd>
  <dt><?= te('sqns.status.appointment_sot') ?></dt>
  <dd><code><?= e($sot) ?></code></dd>
  <dt><?= te('sqns.status.data_scope') ?></dt>
  <dd><code><?= e((string)($payload['data_scope'] ?? 'crm')) ?></code>
    <?php if ((string)($payload['effective_scope'] ?? '') !== (string)($payload['data_scope'] ?? '')): ?>
      <span class="muted">(<?= e((string)($payload['effective_scope'] ?? '')) ?>)</span>
    <?php endif; ?>
  </dd>
  <dt><?= te('sqns.status.outbox') ?></dt>
  <dd><?= (int)($payload['outbox_pending'] ?? 0) ?></dd>
  <dt><?= te('sqns.status.api') ?></dt>
  <dd><?= !empty($payload['api_ready']) ? te('sqns.status.ready') : te('sqns.status.missing') ?></dd>
  <dt><?= te('sqns.status.ledger') ?></dt>
  <dd><?= !empty($payload['ledger_ready']) ? te('sqns.status.ready') : te('sqns.status.missing') ?></dd>
  <dt><?= te('sqns.status.worker') ?></dt>
  <dd><?= !empty($payload['worker_token_configured']) ? te('sqns.status.ready') : te('sqns.status.missing') ?></dd>
  <dt><?= te('sqns.status.webhook') ?></dt>
  <dd><?= !empty($payload['webhook_token_configured']) ? te('sqns.status.ready') : te('sqns.status.missing') ?></dd>
</dl>

<section>
  <h2><?= te('sqns.status.maps') ?></h2>
  <?php if ($maps === []): ?>
    <p class="muted">—</p>
  <?php else: ?>
    <ul>
      <?php foreach ($maps as $entity => $count): ?>
        <li><code><?= e((string)$entity) ?></code>: <?= (int)$count ?></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<section>
  <h2><?= te('sqns.status.jobs') ?></h2>
  <?php if ($jobs === []): ?>
    <p class="muted"><?= te('sqns.status.none') ?></p>
  <?php else: ?>
    <table class="table">
      <thead>
        <tr>
          <th><?= te('sqns.status.col.job') ?></th>
          <th><?= te('sqns.status.col.when') ?></th>
          <th><?= te('sqns.status.col.status') ?></th>
          <th><?= te('sqns.status.col.error') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($jobs as $job): ?>
        <tr>
          <td><code><?= e((string)($job['job'] ?? '')) ?></code></td>
          <td><?= (int)($job['last_run'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$job['last_run'])) : '—' ?></td>
          <td><?= !empty($job['last_ok']) ? te('sqns.status.job_ok') : te('sqns.status.job_fail') ?></td>
          <td class="muted"><?= e((string)($job['last_error'] ?? '')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>

<div class="page-actions">
  <form method="post">
    <input type="hidden" name="action" value="ping">
    <button class="btn-secondary" type="submit"><?= te('sqns.status.ping') ?></button>
  </form>
  <a class="btn-primary" href="/sqns/import"><?= te('sqns.menu.import') ?></a>
  <a class="btn-secondary" href="/sqns/settings"><?= te('sqns.menu.settings') ?></a>
</div>
