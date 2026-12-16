<?php
declare(strict_types=1);
/** @var array<string,mixed> $payload */
$ok = !empty($payload['ok']);
$issues = is_array($payload['issues'] ?? null) ? $payload['issues'] : [];
$notes = is_array($payload['notes'] ?? null) ? $payload['notes'] : [];
$cfg = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
?>
<section class="page-head">
  <h1><?= te('docs_tochka.menu.status') ?></h1>
  <div class="page-actions">
    <?php if (Auth::can('docs_tochka.manage') && Auth::capability('SUPERADMIN_ACCESS')): ?>
      <a class="btn-secondary" href="/docs-tochka/settings"><?= te('docs_tochka.menu.settings') ?></a>
    <?php endif; ?>
  </div>
</section>

<?php if ($ok): ?>
  <div class="flash flash-ok"><?= te('docs_tochka.status.ready') ?></div>
<?php else: ?>
  <div class="flash flash-warn"><?= te('docs_tochka.status.not_ready') ?></div>
  <ul>
    <?php foreach ($issues as $issue): ?>
      <li><?= e((string)$issue) ?></li>
    <?php endforeach; ?>
  </ul>
<?php endif; ?>

<table class="table">
  <tr><th><?= te('docs_tochka.settings.customer_code') ?></th><td><?= e((string)($cfg['customer_code'] ?? '') !== '' ? (string)$cfg['customer_code'] : '—') ?></td></tr>
  <tr><th><?= te('docs_tochka.settings.account_id') ?></th><td><?= e((string)($cfg['account_id'] ?? '') !== '' ? (string)$cfg['account_id'] : '—') ?></td></tr>
  <tr><th><?= te('docs_tochka.settings.connection_id') ?></th><td><?= (int)($payload['connection_id'] ?? 0) ?></td></tr>
  <tr><th><?= te('docs_tochka.status.auth') ?></th><td><?= !empty($payload['auth_ok']) ? te('docs_tochka.status.yes') : te('docs_tochka.status.no') ?></td></tr>
  <tr><th><?= te('docs_tochka.status.table') ?></th><td><?= !empty($payload['table_ready']) ? te('docs_tochka.status.yes') : te('docs_tochka.status.no') ?></td></tr>
</table>

<?php if ($notes !== []): ?>
  <h2><?= te('docs_tochka.status.notes') ?></h2>
  <ul class="muted">
    <?php foreach ($notes as $n): ?>
      <li><?= e((string)$n) ?></li>
    <?php endforeach; ?>
  </ul>
<?php endif; ?>
