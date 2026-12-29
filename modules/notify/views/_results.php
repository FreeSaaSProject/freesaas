<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $results one row per recipient and channel */
/** @var bool $dry nothing was sent */
?>
<ul class="nf-results">
  <?php foreach ($results as $r):
      $status = (string)$r['status'];
      $good = in_array($status, ['queued', 'sent'], true);
      $kind = (string)($r['rcpt_kind'] ?? '');
      $rid = (string)($r['rcpt_id'] ?? '');
      $who = $kind === 'staff' ? (NotifyPick::staff([(int)$rid])[$rid] ?? '#' . $rid)
          : ($kind === 'client' ? (NotifyPick::clientName((int)$rid) ?: NotifyText::subject('client')) : t('notify.who.pick.chat'));
      $why = (string)($r['error'] ?? '');
  ?>
    <li>
      <span class="pill <?= $good ? 'ok' : 'off' ?>"><?= e($dry ? t($good ? 'notify.status.would' : 'notify.status.would_not') : NotifyText::status($status)) ?></span>
      <?= e($who) ?> · <?= e(NotifyText::channel((string)$r['channel'])) ?><?= $why !== '' ? ' — ' . e(NotifyText::reason($why)) : '' ?>
    </li>
  <?php endforeach; ?>
</ul>
