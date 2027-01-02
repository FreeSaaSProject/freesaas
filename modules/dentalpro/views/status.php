<?php
declare(strict_types=1);
/** @var array<string,mixed> $payload */
$maps = is_array($payload['map_counts'] ?? null) ? $payload['map_counts'] : [];
$jobs = is_array($payload['jobs'] ?? null) ? $payload['jobs'] : [];
$sot = (string)($payload['appointment_sot'] ?? 'dentalpro');
?>
<section class="page-head">
  <h1><?= te('dentalpro.status.title') ?></h1>
  <p class="muted"><?= te('dentalpro.status.lede') ?></p>
</section>

<?php if ($sot === 'dentalpro'): ?>
  <div class="flash flash-warn"><?= te('dentalpro.status.sot_dentalpro_hint') ?></div>
<?php else: ?>
  <div class="flash flash-ok"><?= te('dentalpro.status.sot_freesaas_hint') ?></div>
<?php endif; ?>

<?php if (!empty($payload['pseudonymized'])): ?>
  <div class="flash flash-warn"><?= te('dentalpro.status.pseudonymized') ?></div>
<?php endif; ?>

<dl class="kv-list">
  <dt><?= te('dentalpro.status.transport') ?></dt>
  <dd><code><?= e((string)($payload['transport'] ?? '')) ?></code></dd>
  <dt><?= te('dentalpro.status.connection') ?></dt>
  <dd><?= e((string)($payload['connection_code'] ?? '')) ?></dd>
  <dt><?= te('dentalpro.status.pull') ?></dt>
  <dd><?= !empty($payload['pull_enabled']) ? te('dentalpro.status.on') : te('dentalpro.status.off') ?></dd>
  <dt><?= te('dentalpro.status.push') ?></dt>
  <dd><?= !empty($payload['push_enabled']) ? te('dentalpro.status.on') : te('dentalpro.status.off') ?></dd>
  <dt><?= te('dentalpro.status.appointment_sot') ?></dt>
  <dd><code><?= e($sot) ?></code></dd>
  <dt><?= te('dentalpro.status.data_scope') ?></dt>
  <dd><code><?= e((string)($payload['data_scope'] ?? 'crm')) ?></code>
    <?php if ((string)($payload['effective_scope'] ?? '') !== (string)($payload['data_scope'] ?? '')): ?>
      <span class="muted">(<?= e((string)($payload['effective_scope'] ?? '')) ?>)</span>
    <?php endif; ?>
  </dd>
  <dt><?= te('dentalpro.status.outbox') ?></dt>
  <dd><?= (int)($payload['outbox_pending'] ?? 0) ?></dd>
  <dt><?= te('dentalpro.status.api') ?></dt>
  <dd><?= !empty($payload['api_ready']) ? te('dentalpro.status.ready') : te('dentalpro.status.missing') ?></dd>
  <dt><?= te('dentalpro.status.ledger') ?></dt>
  <dd><?= !empty($payload['ledger_ready']) ? te('dentalpro.status.ready') : te('dentalpro.status.missing') ?></dd>
  <dt><?= te('dentalpro.status.worker') ?></dt>
  <dd><?= !empty($payload['worker_token_configured']) ? te('dentalpro.status.ready') : te('dentalpro.status.missing') ?></dd>
</dl>

<section>
  <h2><?= te('dentalpro.status.maps') ?></h2>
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
  <h2><?= te('dentalpro.status.jobs') ?></h2>
  <?php if ($jobs === []): ?>
    <p class="muted"><?= te('dentalpro.status.none') ?></p>
  <?php else: ?>
    <table class="table">
      <thead>
        <tr>
          <th><?= te('dentalpro.status.col.job') ?></th>
          <th><?= te('dentalpro.status.col.when') ?></th>
          <th><?= te('dentalpro.status.col.status') ?></th>
          <th><?= te('dentalpro.status.col.error') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($jobs as $job): ?>
        <tr>
          <td><code><?= e((string)($job['job'] ?? '')) ?></code></td>
          <td><?= (int)($job['last_run'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$job['last_run'])) : '—' ?></td>
          <td><?= !empty($job['last_ok']) ? te('dentalpro.status.job_ok') : te('dentalpro.status.job_fail') ?></td>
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
    <button class="btn-secondary" type="submit"><?= te('dentalpro.status.ping') ?></button>
  </form>
  <a class="btn-primary" href="/dentalpro/import"><?= te('dentalpro.menu.import') ?></a>
  <a class="btn-secondary" href="/dentalpro/settings"><?= te('dentalpro.menu.settings') ?></a>
</div>
