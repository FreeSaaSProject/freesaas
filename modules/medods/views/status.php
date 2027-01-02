<?php
declare(strict_types=1);
/** @var array<string,mixed> $payload */
$maps = is_array($payload['map_counts'] ?? null) ? $payload['map_counts'] : [];
$jobs = is_array($payload['jobs'] ?? null) ? $payload['jobs'] : [];
$sot = (string)($payload['appointment_sot'] ?? 'medods');
?>
<section class="page-head">
  <h1><?= te('medods.status.title') ?></h1>
  <p class="muted"><?= te('medods.status.lede') ?></p>
</section>

<?php if ($sot === 'medods'): ?>
  <div class="flash flash-warn"><?= te('medods.status.sot_medods_hint') ?></div>
<?php else: ?>
  <div class="flash flash-ok"><?= te('medods.status.sot_freesaas_hint') ?></div>
<?php endif; ?>

<?php if (!empty($payload['pseudonymized'])): ?>
  <div class="flash flash-warn"><?= te('medods.status.pseudonymized') ?></div>
<?php endif; ?>

<dl class="kv-list">
  <dt><?= te('medods.status.transport') ?></dt>
  <dd><code><?= e((string)($payload['transport'] ?? '')) ?></code></dd>
  <dt><?= te('medods.status.connection') ?></dt>
  <dd><?= e((string)($payload['connection_code'] ?? '')) ?></dd>
  <dt><?= te('medods.status.pull') ?></dt>
  <dd><?= !empty($payload['pull_enabled']) ? te('medods.status.on') : te('medods.status.off') ?></dd>
  <dt><?= te('medods.status.push') ?></dt>
  <dd><?= !empty($payload['push_enabled']) ? te('medods.status.on') : te('medods.status.off') ?></dd>
  <dt><?= te('medods.status.appointment_sot') ?></dt>
  <dd><code><?= e($sot) ?></code></dd>
  <dt><?= te('medods.status.data_scope') ?></dt>
  <dd><code><?= e((string)($payload['data_scope'] ?? 'crm')) ?></code>
    <?php if ((string)($payload['effective_scope'] ?? '') !== (string)($payload['data_scope'] ?? '')): ?>
      <span class="muted">(<?= e((string)($payload['effective_scope'] ?? '')) ?>)</span>
    <?php endif; ?>
  </dd>
  <dt><?= te('medods.status.outbox') ?></dt>
  <dd><?= (int)($payload['outbox_pending'] ?? 0) ?></dd>
  <dt><?= te('medods.status.api') ?></dt>
  <dd><?= !empty($payload['api_ready']) ? te('medods.status.ready') : te('medods.status.missing') ?></dd>
  <dt><?= te('medods.status.ledger') ?></dt>
  <dd><?= !empty($payload['ledger_ready']) ? te('medods.status.ready') : te('medods.status.missing') ?></dd>
  <dt><?= te('medods.status.worker') ?></dt>
  <dd><?= !empty($payload['worker_token_configured']) ? te('medods.status.ready') : te('medods.status.missing') ?></dd>
</dl>

<section>
  <h2><?= te('medods.status.maps') ?></h2>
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
  <h2><?= te('medods.status.jobs') ?></h2>
  <?php if ($jobs === []): ?>
    <p class="muted"><?= te('medods.status.none') ?></p>
  <?php else: ?>
    <table class="table">
      <thead>
        <tr>
          <th><?= te('medods.status.col.job') ?></th>
          <th><?= te('medods.status.col.when') ?></th>
          <th><?= te('medods.status.col.status') ?></th>
          <th><?= te('medods.status.col.error') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($jobs as $job): ?>
        <tr>
          <td><code><?= e((string)($job['job'] ?? '')) ?></code></td>
          <td><?= (int)($job['last_run'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$job['last_run'])) : '—' ?></td>
          <td><?= !empty($job['last_ok']) ? te('medods.status.job_ok') : te('medods.status.job_fail') ?></td>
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
    <button class="btn-secondary" type="submit"><?= te('medods.status.ping') ?></button>
  </form>
  <a class="btn-primary" href="/medods/import"><?= te('medods.menu.import') ?></a>
  <a class="btn-secondary" href="/medods/settings"><?= te('medods.menu.settings') ?></a>
</div>
