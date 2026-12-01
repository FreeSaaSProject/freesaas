<?php
declare(strict_types=1);
/** @var array<string,int> $counts */
/** @var string $status */
$counts = is_array($counts ?? null) ? $counts : [];
$status = (string)($status ?? 'ok');
?>
<fieldset class="advisor-settings-summary advisor-sev-<?= e($status) ?>">
  <legend><?= te('advisor.module.name') ?></legend>
  <p>
    <strong><?= te('advisor.status.' . $status) ?></strong>
    <span class="muted"><?= te('advisor.counts', [
        'danger' => (string)(int)($counts['danger'] ?? 0),
        'warn' => (string)(int)($counts['warn'] ?? 0),
        'info' => (string)(int)($counts['info'] ?? 0),
    ]) ?></span>
  </p>
  <p><a href="/advisor"><?= te('advisor.settings.open') ?></a></p>
</fieldset>
