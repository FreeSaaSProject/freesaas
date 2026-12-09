<?php
declare(strict_types=1);
/** @var array<string,list<array<string,mixed>>> $board */
/** @var list<string> $cols */
$active = 'board';
require __DIR__ . '/_nav.php';
?>
<div class="social-board">
  <?php foreach ($cols as $col): ?>
    <div class="social-board__col">
      <h3><?= te('social.status.' . $col) ?></h3>
      <?php if ($board[$col] === []): ?>
        <p class="social-muted"><?= te('social.board.empty') ?></p>
      <?php else: ?>
        <?php foreach ($board[$col] as $p): ?>
          <div class="social-card">
            <a href="/social/posts/<?= (int)$p['id'] ?>"><?= e((string)($p['title'] !== '' ? $p['title'] : ('#' . $p['id']))) ?></a>
            <div class="social-muted">
              <?= e((string)$p['locale']) ?> · <?= e((string)($p['channel_name'] ?? '')) ?>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>
