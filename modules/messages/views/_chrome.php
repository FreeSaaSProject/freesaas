<?php
$mailboxes = MessagesOwner::sharedMailboxes();
$currentMailbox = MessagesOwner::userId();
$actorMailbox = MessagesOwner::actorId();
$otherShared = false;
foreach ($mailboxes as $mailbox) {
    if ((int)$mailbox['id'] !== $actorMailbox) {
        $otherShared = true;
        break;
    }
}
?>
<?php if (MessagesOwner::viewingShared()): ?>
<p class="messages-share-banner" role="status"><?= te('messages.share.banner') ?></p>
<?php endif; ?>
<?php if ($otherShared || MessagesOwner::viewingOther()): ?>
<form class="messages-mailbox" method="get">
  <label><?= te('messages.share.mailbox') ?>
    <select name="owner_id" onchange="this.form.submit()">
      <option value="<?= (int)$actorMailbox ?>"<?= $currentMailbox === $actorMailbox ? ' selected' : '' ?>><?= te('messages.share.mailbox_own') ?></option>
      <?php foreach ($mailboxes as $mailbox): ?>
        <?php if ((int)$mailbox['id'] === $actorMailbox) { continue; } ?>
        <option value="<?= (int)$mailbox['id'] ?>"<?= (int)$mailbox['id'] === $currentMailbox ? ' selected' : '' ?>><?= e((string)$mailbox['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <noscript><button type="submit" class="btn"><?= te('messages.share.mailbox_go') ?></button></noscript>
</form>
<?php endif; ?>
