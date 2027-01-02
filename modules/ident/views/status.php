<?php
declare(strict_types=1);
/** @var array<string,mixed> $payload */
$maps = is_array($payload['map_counts'] ?? null) ? $payload['map_counts'] : [];
$jobs = is_array($payload['jobs'] ?? null) ? $payload['jobs'] : [];
$sot = (string)($payload['appointment_sot'] ?? 'ident');
?>
<section class="page-head">
  <h1><?= te('ident.status.title') ?></h1>
  <p class="muted"><?= te('ident.status.lede') ?></p>
</section>

<?php if ($sot === 'ident'): ?>
  <div class="flash flash-warn"><?= te('ident.status.sot_ident_hint') ?></div>
<?php else: ?>
  <div class="flash flash-ok"><?= te('ident.status.sot_freesaas_hint') ?></div>
<?php endif; ?>

<?php if (!empty($payload['pseudonymized'])): ?>
  <div class="flash flash-warn"><?= te('ident.status.pseudonymized') ?></div>
<?php endif; ?>

<dl class="kv-list">
  <dt><?= te('ident.status.transport') ?></dt>
  <dd><code><?= e((string)($payload['transport'] ?? '')) ?></code></dd>
  <dt><?= te('ident.status.connection') ?></dt>
  <dd><?= e((string)($payload['connection_code'] ?? '')) ?></dd>
  <dt><?= te('ident.status.pull') ?></dt>
  <dd><?= !empty($payload['pull_enabled']) ? te('ident.status.on') : te('ident.status.off') ?></dd>
  <dt><?= te('ident.status.push') ?></dt>
  <dd><?= !empty($payload['push_enabled']) ? te('ident.status.on') : te('ident.status.off') ?></dd>
  <dt><?= te('ident.status.appointment_sot') ?></dt>
  <dd><code><?= e($sot) ?></code></dd>
  <dt><?= te('ident.status.data_scope') ?></dt>
  <dd><code><?= e((string)($payload['data_scope'] ?? 'crm')) ?></code>
    <?php if ((string)($payload['effective_scope'] ?? '') !== (string)($payload['data_scope'] ?? '')): ?>
      <span class="muted">(<?= e((string)($payload['effective_scope'] ?? '')) ?>)</span>
    <?php endif; ?>
  </dd>
  <dt><?= te('ident.status.outbox') ?></dt>
  <dd><?= (int)($payload['outbox_pending'] ?? 0) ?></dd>
  <dt><?= te('ident.status.api') ?></dt>
  <dd><?= !empty($payload['api_ready']) ? te('ident.status.ready') : te('ident.status.missing') ?></dd>
  <dt><?= te('ident.status.service_url') ?></dt>
  <dd><code><?= e((string)($payload['service_url'] ?? '')) ?></code></dd>
  <dt><?= te('ident.status.timetable') ?></dt>
  <dd><?php
    $tt = (int)($payload['timetable_received_at'] ?? 0);
    echo $tt > 0 ? e(date('Y-m-d H:i', $tt)) : te('ident.status.missing');
  ?></dd>
  <dt><?= te('ident.status.ledger') ?></dt>
  <dd><?= !empty($payload['ledger_ready']) ? te('ident.status.ready') : te('ident.status.missing') ?></dd>
  <dt><?= te('ident.status.worker') ?></dt>
  <dd><?= !empty($payload['worker_token_configured']) ? te('ident.status.ready') : te('ident.status.missing') ?></dd>
</dl>

<section>
  <h2><?= te('ident.status.maps') ?></h2>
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
  <h2><?= te('ident.status.jobs') ?></h2>
  <?php if ($jobs === []): ?>
    <p class="muted"><?= te('ident.status.none') ?></p>
  <?php else: ?>
    <table class="table">
      <thead>
        <tr>
          <th><?= te('ident.status.col.job') ?></th>
          <th><?= te('ident.status.col.when') ?></th>
          <th><?= te('ident.status.col.status') ?></th>
          <th><?= te('ident.status.col.error') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($jobs as $job): ?>
        <tr>
          <td><code><?= e((string)($job['job'] ?? '')) ?></code></td>
          <td><?= (int)($job['last_run'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$job['last_run'])) : '—' ?></td>
          <td><?= !empty($job['last_ok']) ? te('ident.status.job_ok') : te('ident.status.job_fail') ?></td>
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
    <button class="btn-secondary" type="submit"><?= te('ident.status.ping') ?></button>
  </form>
  <a class="btn-primary" href="/ident/import"><?= te('ident.menu.import') ?></a>
  <a class="btn-secondary" href="/ident/settings"><?= te('ident.menu.settings') ?></a>
</div>
