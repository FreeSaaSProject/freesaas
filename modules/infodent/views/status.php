<?php
declare(strict_types=1);
/** @var array<string,mixed> $payload */
$maps = is_array($payload['map_counts'] ?? null) ? $payload['map_counts'] : [];
$jobs = is_array($payload['jobs'] ?? null) ? $payload['jobs'] : [];
$sot = (string)($payload['appointment_sot'] ?? 'infodent');
?>
<section class="page-head">
  <h1><?= te('infodent.status.title') ?></h1>
  <p class="muted"><?= te('infodent.status.lede') ?></p>
</section>

<?php if ($sot === 'infodent'): ?>
  <div class="flash flash-warn"><?= te('infodent.status.sot_infodent_hint') ?></div>
<?php else: ?>
  <div class="flash flash-ok"><?= te('infodent.status.sot_freesaas_hint') ?></div>
<?php endif; ?>

<dl class="kv-list">
  <dt><?= te('infodent.status.transport') ?></dt>
  <dd><code><?= e((string)($payload['transport'] ?? '')) ?></code></dd>
  <dt><?= te('infodent.status.clinic') ?></dt>
  <dd><?= e((string)($payload['clinic_host'] ?? '')) ?></dd>
  <dt><?= te('infodent.status.pull') ?></dt>
  <dd><?= !empty($payload['pull_enabled']) ? te('infodent.status.on') : te('infodent.status.off') ?></dd>
  <dt><?= te('infodent.status.push') ?></dt>
  <dd><?= !empty($payload['push_enabled']) ? te('infodent.status.on') : te('infodent.status.off') ?></dd>
  <dt><?= te('infodent.status.appointment_sot') ?></dt>
  <dd><code><?= e($sot) ?></code></dd>
  <dt><?= te('infodent.status.outbox') ?></dt>
  <dd><?= (int)($payload['outbox_pending'] ?? 0) ?></dd>
  <dt><?= te('infodent.status.api') ?></dt>
  <dd><?= !empty($payload['api_ready']) ? te('infodent.status.ready') : te('infodent.status.missing') ?></dd>
  <dt><?= te('infodent.status.bi') ?></dt>
  <dd><?= !empty($payload['bi_enabled']) ? te('infodent.status.on') : te('infodent.status.off') ?></dd>
  <dt><?= te('infodent.status.keep_identity') ?></dt>
  <dd><?= !empty($payload['keep_identity']) ? te('infodent.status.on') : te('infodent.status.off') ?></dd>
  <dt><?= te('infodent.status.keep_clinical') ?></dt>
  <dd><?= !empty($payload['keep_clinical']) ? te('infodent.status.on') : te('infodent.status.off') ?></dd>
  <dt><?= te('infodent.status.ledger') ?></dt>
  <dd><?= !empty($payload['ledger_ready']) ? te('infodent.status.ready') : te('infodent.status.missing') ?></dd>
  <dt><?= te('infodent.status.worker') ?></dt>
  <dd><?= !empty($payload['worker_token_configured']) ? te('infodent.status.ready') : te('infodent.status.missing') ?></dd>
</dl>

<section>
  <h2><?= te('infodent.status.maps') ?></h2>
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
  <h2><?= te('infodent.status.jobs') ?></h2>
  <?php if ($jobs === []): ?>
    <p class="muted"><?= te('infodent.status.none') ?></p>
  <?php else: ?>
    <table class="table">
      <thead>
        <tr>
          <th><?= te('infodent.status.col.job') ?></th>
          <th><?= te('infodent.status.col.when') ?></th>
          <th><?= te('infodent.status.col.status') ?></th>
          <th><?= te('infodent.status.col.error') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($jobs as $job): ?>
        <tr>
          <td><code><?= e((string)($job['job'] ?? '')) ?></code></td>
          <td><?= (int)($job['last_run'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$job['last_run'])) : '—' ?></td>
          <td><?= !empty($job['last_ok']) ? te('infodent.status.job_ok') : te('infodent.status.job_fail') ?></td>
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
    <button class="btn-secondary" type="submit"><?= te('infodent.status.ping') ?></button>
  </form>
  <a class="btn-primary" href="/infodent/import"><?= te('infodent.menu.import') ?></a>
  <a class="btn-secondary" href="/infodent/settings"><?= te('infodent.menu.settings') ?></a>
</div>
