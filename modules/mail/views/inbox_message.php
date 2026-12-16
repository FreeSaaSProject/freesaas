<?php
declare(strict_types=1);
/** @var array<string,mixed> $message */
/** @var array{prev:?array<string,mixed>,next:?array<string,mixed>} $neighbors */
/** @var list<array<string,mixed>> $thread */
/** @var string $accountLabel */
$message = is_array($message ?? null) ? $message : [];
$neighbors = is_array($neighbors ?? null) ? $neighbors : ['prev' => null, 'next' => null];
$thread = is_array($thread ?? null) ? $thread : [];
$accountLabel = (string)($accountLabel ?? '');
$mid = (int)($message['id'] ?? 0);
$mailTab = 'inbox';
require __DIR__ . '/_nav.php';

$from = trim((string)($message['from_name'] ?? ''));
$fromAddr = (string)($message['from'] ?? '');
$fromLabel = $from !== '' ? ($from . ' <' . $fromAddr . '>') : $fromAddr;
?>
<article class="mail-read">
  <header class="mail-read-head">
    <div class="mail-read-nav page-actions">
      <a class="btn" href="/mail/inbox"><?= te('mail.inbox.back') ?></a>
      <?php if (is_array($neighbors['prev'] ?? null)): ?>
        <a class="btn" href="/mail/inbox/<?= (int)$neighbors['prev']['ID'] ?>"><?= te('mail.inbox.nav_older') ?></a>
      <?php endif; ?>
      <?php if (is_array($neighbors['next'] ?? null)): ?>
        <a class="btn" href="/mail/inbox/<?= (int)$neighbors['next']['ID'] ?>"><?= te('mail.inbox.nav_newer') ?></a>
      <?php endif; ?>
      <?php
        $dialogPeer = MailDialogs::normalizePeer((string)($message['from'] ?? ''));
        if ($dialogPeer !== '' && MailDialogs::canUse()):
      ?>
        <a class="btn" href="<?= e(MailDialogs::dialogUrl($dialogPeer)) ?>"><?= te('mail.dialogs.open') ?></a>
      <?php endif; ?>
      <?php foreach ((is_array($messageActions ?? null) ? $messageActions : []) as $act): ?>
        <a class="btn" href="<?= e((string)$act['href']) ?>"><?= e((string)$act['label']) ?></a>
      <?php endforeach; ?>
      <form method="post" class="inline-form" onsubmit="return confirm(<?= json_encode(t('mail.inbox.confirm_delete'), JSON_UNESCAPED_UNICODE) ?>)">
        <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
        <input type="hidden" name="action" value="delete">
        <button class="btn-danger" type="submit"><?= te('mail.btn.delete') ?></button>
      </form>
    </div>
    <h2 class="mail-read-subject"><?= e((string)($message['subject'] ?? '')) ?></h2>
    <div class="mail-read-meta">
      <div><strong><?= te('mail.inbox.col.from') ?>:</strong> <?= e($fromLabel) ?></div>
      <div><strong><?= te('mail.draft.field.to') ?>:</strong> <?= e((string)($message['to'] ?? '')) ?></div>
      <?php if ((string)($message['cc'] ?? '') !== ''): ?>
        <div><strong><?= te('mail.draft.field.cc') ?>:</strong> <?= e((string)$message['cc']) ?></div>
      <?php endif; ?>
      <?php if ($accountLabel !== ''): ?>
        <div><strong><?= te('mail.filter.account') ?>:</strong> <?= e($accountLabel) ?></div>
      <?php endif; ?>
      <div><strong><?= te('mail.inbox.col.received') ?>:</strong>
        <?= (int)($message['received_at'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$message['received_at'])) : '—' ?>
      </div>
    </div>
  </header>

  <?php if (count($thread) > 1): ?>
  <section class="mail-thread" aria-label="<?= te('mail.inbox.thread_aria') ?>">
    <h3><?= te('mail.inbox.thread_title') ?></h3>
    <ul class="mail-thread-list">
      <?php foreach ($thread as $t): ?>
        <?php
          $tid = (int)($t['ID'] ?? 0);
          $tFrom = trim((string)($t['FROM_NAME'] ?? ''));
          $tAddr = (string)($t['FROM_ADDR'] ?? '');
          $tLabel = $tFrom !== '' ? $tFrom : $tAddr;
        ?>
        <li>
          <a class="<?= $tid === $mid ? 'is-current' : '' ?>" href="/mail/inbox/<?= $tid ?>">
            <strong><?= e($tLabel) ?></strong>
            <span><?= e((string)($t['SUBJECT'] ?? '')) ?></span>
            <span class="mail-thread-when"><?= (int)($t['RECEIVED_AT'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$t['RECEIVED_AT'])) : '' ?></span>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>

  <pre class="mail-read-body"><?= e((string)($message['text'] ?? '')) ?></pre>
</article>
