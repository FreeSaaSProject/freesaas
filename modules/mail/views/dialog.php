<?php
declare(strict_types=1);
/** @var array<string,mixed> $dialog */
/** @var int $clientId */
/** @var string $clientName */
$dialog = is_array($dialog ?? null) ? $dialog : [];
$clientId = (int)($clientId ?? 0);
$clientName = (string)($clientName ?? '');
$peer = (string)($dialog['peer'] ?? '');
$name = trim((string)($dialog['name'] ?? ''));
$items = is_array($dialog['items'] ?? null) ? $dialog['items'] : [];
$mailTab = 'dialogs';
require __DIR__ . '/_nav.php';
$title = $name !== '' ? $name : $peer;
?>
<section class="page-head">
  <div class="page-actions">
    <a class="btn" href="/mail/dialogs"><?= te('mail.dialogs.back') ?></a>
    <?php if ($clientId > 0): ?>
      <a class="btn" href="/clients/<?= $clientId ?>"><?= te('mail.dialogs.open_client', ['name' => $clientName !== '' ? $clientName : ('#' . $clientId)]) ?></a>
    <?php endif; ?>
  </div>
  <h2 class="mail-read-subject" style="margin:0.5rem 0 0.15rem"><?= e($title) ?></h2>
  <?php if ($name !== '' && $name !== $peer): ?>
    <p class="muted" style="margin:0"><?= e($peer) ?></p>
  <?php endif; ?>
  <p class="lede" style="margin-top:0.35rem"><?= te('mail.dialog.lede') ?></p>
</section>

<?php if ($items === []): ?>
  <p class="muted"><?= te('mail.dialog.empty') ?></p>
<?php else: ?>
<div class="mail-dialog" role="log" aria-label="<?= te('mail.dialog.aria') ?>">
  <?php foreach ($items as $row): ?>
    <?php
      $dir = (string)($row['dir'] ?? 'in');
      $isOut = $dir === 'out';
      $st = (int)($row['status'] ?? 0);
      $err = trim((string)($row['error'] ?? ''));
      $bubbleClass = 'mail-bubble ' . ($isOut ? 'is-out' : 'is-in');
      if ($isOut && $st === 3) {
          $bubbleClass .= ' is-error';
      }
      if (!$isOut && empty($row['seen'])) {
          $bubbleClass .= ' is-unread';
      }
    ?>
    <article class="<?= e($bubbleClass) ?>">
      <header class="mail-bubble-head">
        <span class="mail-bubble-dir"><?= $isOut ? te('mail.dialogs.dir.out') : te('mail.dialogs.dir.in') ?></span>
        <?php if ($isOut && $st > 0): ?>
          <span class="mail-status <?= $st === 3 ? 'is-error' : ($st === 2 ? 'is-sent' : 'is-pending') ?>"><?= te('mail.sends.status.' . $st) ?></span>
        <?php endif; ?>
        <time class="muted" datetime="<?= (int)($row['at'] ?? 0) > 0 ? e(date('c', (int)$row['at'])) : '' ?>">
          <?= (int)($row['at'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$row['at'])) : '—' ?>
        </time>
      </header>
      <?php if ((string)($row['subject'] ?? '') !== ''): ?>
        <h3 class="mail-bubble-subject"><?= e((string)$row['subject']) ?></h3>
      <?php endif; ?>
      <?php if ((string)($row['preview'] ?? '') !== ''): ?>
        <p class="mail-bubble-body"><?= e((string)$row['preview']) ?></p>
      <?php endif; ?>
      <?php if ($err !== ''): ?>
        <p class="mail-row-error"><?= e($err) ?></p>
      <?php endif; ?>
      <footer class="mail-bubble-foot">
        <a href="<?= e((string)($row['href'] ?? '#')) ?>"><?= te('mail.dialog.open_full') ?></a>
      </footer>
    </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>
