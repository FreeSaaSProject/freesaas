<?php
declare(strict_types=1);
/** @var list<array<string,string>> $checks */
/** @var array<string,mixed> $health */
$checks = is_array($checks ?? null) ? $checks : [];
$summary = is_array($health['summary'] ?? null) ? $health['summary'] : [];
?>
<details class="advisor-fold advisor-checks" data-advisor-checks>
  <summary><?= te('advisor.checks.title', ['n' => (string)count($checks)]) ?></summary>
  <p class="muted">
    <?= te('advisor.checks.counts', [
        'ok' => (string)(int)($summary['ok'] ?? 0),
        'degraded' => (string)(int)($summary['degraded'] ?? 0),
        'fail' => (string)(int)($summary['fail'] ?? 0),
        'skipped' => (string)(int)($summary['skipped'] ?? 0),
    ]) ?>
  </p>
  <div class="advisor-checks-filter">
    <input type="search" data-advisor-checks-q placeholder="<?= te('advisor.checks.search') ?>" aria-label="<?= te('advisor.checks.search') ?>">
    <select data-advisor-checks-status aria-label="<?= te('advisor.checks.state') ?>">
      <option value=""><?= te('advisor.checks.state_all') ?></option>
      <?php foreach (['ok', 'degraded', 'fail', 'skipped'] as $st): ?>
        <option value="<?= e($st) ?>"><?= te('advisor.checks.st.' . $st) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <ul class="advisor-checks-list">
    <?php foreach ($checks as $c): ?>
      <li class="advisor-check advisor-check-<?= e($c['status']) ?>"
          data-status="<?= e($c['status']) ?>"
          data-text="<?= e(mb_strtolower($c['id'] . ' ' . $c['module'] . ' ' . $c['title'] . ' ' . $c['message'])) ?>">
        <span class="advisor-check-st"><?= te('advisor.checks.st.' . $c['status']) ?></span>
        <span class="advisor-check-main">
          <strong><?= e($c['title'] !== '' ? $c['title'] : $c['id']) ?></strong>
          <code><?= e($c['id']) ?></code>
          <?php if ($c['message'] !== ''): ?><span class="muted"><?= e($c['message']) ?></span><?php endif; ?>
        </span>
      </li>
    <?php endforeach; ?>
  </ul>
</details>
