<?php
declare(strict_types=1);
/** @var array<string,mixed> $payload */
$maps = is_array($payload['map_counts'] ?? null) ? $payload['map_counts'] : [];
$jobs = is_array($payload['jobs'] ?? null) ? $payload['jobs'] : [];
$sot = (string)($payload['appointment_sot'] ?? 'adenta');
?>
<section class="page-head">
  <h1><?= te('adenta.status.title') ?></h1>
  <p class="muted"><?= te('adenta.status.lede') ?></p>
</section>

<?php if ($sot === 'adenta'): ?>
  <div class="flash flash-warn"><?= te('adenta.status.sot_adenta_hint') ?></div>
<?php else: ?>
  <div class="flash flash-ok"><?= te('adenta.status.sot_freesaas_hint') ?></div>
<?php endif; ?>

<?php if (!empty($payload['pseudonymized'])): ?>
  <div class="flash flash-warn"><?= te('adenta.status.pseudonymized') ?></div>
<?php endif; ?>

<dl class="kv-list">
  <dt><?= te('adenta.status.transport') ?></dt>
  <dd><code><?= e((string)($payload['transport'] ?? '')) ?></code></dd>
  <dt><?= te('adenta.status.connection') ?></dt>
  <dd><?= e((string)($payload['connection_code'] ?? '')) ?></dd>
  <dt><?= te('adenta.status.pull') ?></dt>
  <dd><?= !empty($payload['pull_enabled']) ? te('adenta.status.on') : te('adenta.status.off') ?></dd>
  <dt><?= te('adenta.status.push') ?></dt>
  <dd><?= !empty($payload['push_enabled']) ? te('adenta.status.on') : te('adenta.status.off') ?></dd>
  <dt><?= te('adenta.status.appointment_sot') ?></dt>
  <dd><code><?= e($sot) ?></code></dd>
  <dt><?= te('adenta.status.data_scope') ?></dt>
  <dd><code><?= e((string)($payload['data_scope'] ?? 'crm')) ?></code>
    <?php if ((string)($payload['effective_scope'] ?? '') !== (string)($payload['data_scope'] ?? '')): ?>
      <span class="muted">(<?= e((string)($payload['effective_scope'] ?? '')) ?>)</span>
    <?php endif; ?>
  </dd>
  <dt><?= te('adenta.status.outbox') ?></dt>
  <dd><?= (int)($payload['outbox_pending'] ?? 0) ?></dd>
  <dt><?= te('adenta.status.api') ?></dt>
  <dd><?= !empty($payload['api_ready']) ? te('adenta.status.ready') : te('adenta.status.missing') ?></dd>
  <dt><?= te('adenta.status.service_url') ?></dt>
  <dd><code><?= e((string)($payload['service_url'] ?? '')) ?></code></dd>
  <dt><?= te('adenta.status.journal') ?></dt>
  <dd><?php
    $tt = (int)($payload['journal_received_at'] ?? 0);
    echo $tt > 0 ? e(date('Y-m-d H:i', $tt)) : te('adenta.status.missing');
  ?></dd>
  <dt><?= te('adenta.status.ledger') ?></dt>
  <dd><?= !empty($payload['ledger_ready']) ? te('adenta.status.ready') : te('adenta.status.missing') ?></dd>
  <dt><?= te('adenta.status.worker') ?></dt>
  <dd><?= !empty($payload['worker_token_configured']) ? te('adenta.status.ready') : te('adenta.status.missing') ?></dd>
</dl>

<section>
  <h2><?= te('adenta.status.maps') ?></h2>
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
  <h2><?= te('adenta.status.jobs') ?></h2>
  <?php if ($jobs === []): ?>
    <p class="muted"><?= te('adenta.status.none') ?></p>
  <?php else: ?>
    <table class="table">
      <thead>
        <tr>
          <th><?= te('adenta.status.col.job') ?></th>
          <th><?= te('adenta.status.col.when') ?></th>
          <th><?= te('adenta.status.col.status') ?></th>
          <th><?= te('adenta.status.col.error') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($jobs as $job): ?>
        <tr>
          <td><code><?= e((string)($job['job'] ?? '')) ?></code></td>
          <td><?= (int)($job['last_run'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$job['last_run'])) : '—' ?></td>
          <td><?= !empty($job['last_ok']) ? te('adenta.status.job_ok') : te('adenta.status.job_fail') ?></td>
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
    <button class="btn-secondary" type="submit"><?= te('adenta.status.ping') ?></button>
  </form>
  <a class="btn-primary" href="/adenta/import"><?= te('adenta.menu.import') ?></a>
  <a class="btn-secondary" href="/adenta/settings"><?= te('adenta.menu.settings') ?></a>
</div>
