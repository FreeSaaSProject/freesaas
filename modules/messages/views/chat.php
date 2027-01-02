<?php
declare(strict_types=1);
/** @var array<string,mixed> $chat */
/** @var array<string,mixed>|null $account */
/** @var list<array<string,mixed>> $messages */
/** @var array<string,int> $caps */
/** @var array<string,mixed>|null $draft */
/** @var list<array<string,mixed>> $pending */
/** @var string $replyTo */
/** @var string $error */
/** @var string $flash */
/** @var bool $canLoadOlder */
/** @var bool $canPageOlder */
/** @var int $beforeAt */
/** @var bool $catchUp */
$oldest = $messages[0] ?? null;
$catchUp = !empty($catchUp);
$canLoadOlder = !empty($canLoadOlder);
$canPageOlder = !empty($canPageOlder);
$beforeAt = (int)($beforeAt ?? 0);
$title = (string)$chat['TITLE'];
$contactId = (int)$chat['CONTACT_ID'];
?>
<div class="messages-app messages-thread-app">
  <?php require __DIR__ . '/_chrome.php'; ?>
  <header class="messages-thread-head">
    <a class="messages-back" href="/messages"><?= te('messages.chat.back') ?></a>
    <?= MessagesUi::channelMark(is_array($account) ? (string)$account['PROVIDER'] : '') ?>
    <div class="messages-thread-who">
      <strong><?= e($title) ?></strong>
      <span class="muted"><?= e(is_array($account) ? MessagesUi::accountLabel($account) : '') ?><?php if ($contactId > 0): ?> · <a href="/messages/contact/<?= $contactId ?>"><?= te('messages.inbox.person') ?></a><?php endif; ?></span>
    </div>
  </header>
  <?php if ($error !== ''): ?><p class="flash-error"><?= e($error) ?></p><?php endif; ?>
  <?php if ($flash !== ''): ?><p class="flash-ok"><?= e($flash) ?></p><?php endif; ?>
  <?php if ((int)$chat['HISTORY_GAP'] === 1): ?>
    <p class="messages-gap muted"><?= te('messages.chat.gap') ?></p>
  <?php endif; ?>
  <?php if ($beforeAt > 0): ?>
    <p class="messages-older"><a href="/messages/chat/<?= (int)$chat['ID'] ?>"><?= te('messages.chat.latest') ?></a></p>
  <?php endif; ?>
  <?php if ($catchUp): ?>
    <p class="messages-catchup muted" id="messages-photos-status"><?= te('messages.chat.catchup') ?></p>
    <div id="messages-photos-overlay" hidden></div>
    <script>
      window.MESSAGES_CSRF = <?= json_encode(class_exists('Csrf', false) ? Csrf::token() : '', JSON_UNESCAPED_UNICODE) ?>;
      window.MESSAGES_PHOTOS = <?= json_encode([
          'chat_id' => (int)$chat['ID'],
          'failed' => t('messages.err.photos'),
      ], JSON_UNESCAPED_UNICODE) ?>;
    </script>
  <?php endif; ?>
  <?php if ($canPageOlder && is_array($oldest)): ?>
    <p class="messages-older"><a href="/messages/chat/<?= (int)$chat['ID'] ?>?before_at=<?= (int)$oldest['SENT_AT'] ?>&before_id=<?= (int)$oldest['ID'] ?>"><?= te('messages.chat.older') ?></a></p>
  <?php elseif ($canLoadOlder): ?>
    <form method="post" class="messages-older" data-history-job>
      <input type="hidden" name="action" value="history">
      <input type="hidden" name="chat_id" value="<?= (int)$chat['ID'] ?>">
      <button type="submit"><?= te('messages.chat.older') ?></button>
    </form>
    <?= View::capture('_longjob_panel', [
        'longjobId' => 'messages-history',
        'longjobTitle' => t('messages.longjob.history_title'),
        'longjobDualBars' => false,
        'longjobShowBytes' => false,
    ], 'core') ?>
    <script>
      window.MESSAGES_CSRF = <?= json_encode(class_exists('Csrf', false) ? Csrf::token() : '', JSON_UNESCAPED_UNICODE) ?>;
      window.MESSAGES_HISTORY_TITLE = <?= json_encode(t('messages.longjob.history_title'), JSON_UNESCAPED_UNICODE) ?>;
      window.MESSAGES_I18N = <?= json_encode([
          'starting' => t('core.longjob.starting'),
          'badJson' => t('core.longjob.bad_json'),
          'abort' => t('core.longjob.abort'),
          'ok' => t('core.longjob.ok'),
          'done' => t('core.longjob.done_title'),
          'error' => t('core.longjob.error_title'),
      ], JSON_UNESCAPED_UNICODE) ?>;
    </script>
  <?php endif; ?>
  <ol class="messages-thread">
    <?php foreach ($messages as $message): ?>
      <li class="messages-bubble messages-<?= e((string)$message['DIRECTION']) ?><?= !empty($message['DELETED']) ? ' is-deleted' : '' ?>">
        <?php if ((string)$chat['KIND'] !== 'direct'): ?>
          <?php
            $who = trim((string)$message['SENDER_NAME']);
            if ($who === '' && (string)$message['DIRECTION'] !== 'out' && trim((string)($message['SENDER_EXT'] ?? '')) !== '') {
                $who = t('messages.chat.unknown_sender');
            }
          ?>
          <?php if ($who !== ''): ?>
            <div class="messages-meta"><?= e($who) ?></div>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ((string)$message['REPLY_TO'] !== ''): ?><div class="muted"><?= te('messages.chat.reply_to') ?> <?= e((string)$message['REPLY_TO']) ?></div><?php endif; ?>
        <?php if (!empty($message['FORWARDED'])): ?>
          <?php $forwardFrom = trim((string)($message['FORWARD_FROM'] ?? '')); ?>
          <div class="messages-forward muted"><?= $forwardFrom !== '' ? te('messages.chat.forwarded_from', ['name' => $forwardFrom]) : te('messages.chat.forwarded') ?></div>
        <?php endif; ?>
        <?php foreach (is_array($message['photos'] ?? null) ? $message['photos'] : [] as $photo): ?>
          <a class="messages-photo" href="<?= e((string)$photo['url']) ?>" target="_blank" rel="noopener">
            <img src="<?= e((string)$photo['url']) ?>?thumb=1" alt="<?= te('messages.chat.photo') ?>" loading="lazy">
          </a>
        <?php endforeach; ?>
        <?php if (empty($message['photos']) && (string)$message['TEXT'] === '[attachment]'): ?>
          <div class="messages-photo-wait muted"><?= te('messages.chat.photo_loading') ?></div>
        <?php elseif (empty($message['photos']) || (string)$message['TEXT'] !== '[attachment]'): ?>
        <div class="messages-bubble-text"><?= !empty($message['DELETED']) ? te('messages.chat.deleted') : MessagesIngest::readableHtml((string)$message['TEXT']) ?></div>
        <?php endif; ?>
        <?php foreach (MessagesRepository::reactions((int)$message['ID']) as $reaction): ?>
          <span class="messages-react"><?= e((string)$reaction['EMOJI']) ?></span>
        <?php endforeach; ?>
        <div class="messages-bubble-foot">
          <time><?= e(MessagesUi::stamp((int)$message['SENT_AT'])) ?><?php if (!empty($message['EDITED'])): ?> · <?= te('messages.chat.edited') ?><?php endif; ?></time>
          <span class="messages-actions">
            <?php if (!empty($caps['reply'])): ?>
              <a href="/messages/chat/<?= (int)$chat['ID'] ?>?reply_to=<?= e(rawurlencode((string)$message['EXT_ID'])) ?>"><?= te('messages.chat.reply') ?></a>
            <?php endif; ?>
            <?php if (!empty($caps['react'])): ?>
              <form method="post">
                <input type="hidden" name="action" value="react">
                <input type="hidden" name="message_ext" value="<?= e((string)$message['EXT_ID']) ?>">
                <input type="hidden" name="emoji" value="+">
                <button type="submit"><?= te('messages.chat.react') ?></button>
              </form>
            <?php endif; ?>
          </span>
        </div>
      </li>
    <?php endforeach; ?>
  </ol>
  <?php foreach ($pending as $row): ?>
    <p class="muted messages-pending"><?= te('messages.outbox.status.' . (int)$row['STATUS']) ?><?php $why = trim((string)($row['ERROR'] ?? '')); if ($why !== '' && (int)$row['STATUS'] === MessagesOutbox::FAILED && in_array($why, ['send_disabled', 'send_failed', 'unknown_chat', 'empty', 'not_signed_in'], true)): ?> · <?= te('messages.outbox.error.' . $why) ?><?php endif; ?>: <?= e((string)$row['TEXT']) ?></p>
  <?php endforeach; ?>
  <?php if (!empty($caps['send']) && Auth::can('messages.send')): ?>
    <form method="post" class="messages-compose">
      <input type="hidden" name="action" value="send">
      <?php if ($replyTo !== ''): ?>
        <input type="hidden" name="reply_to" value="<?= e($replyTo) ?>">
        <p class="muted"><?= te('messages.chat.reply_to') ?> <?= e($replyTo) ?></p>
      <?php endif; ?>
      <textarea name="text" rows="2" required placeholder="<?= te('messages.chat.placeholder') ?>"><?= e((string)($draft['TEXT'] ?? '')) ?></textarea>
      <button type="submit" class="btn-primary"><?= te('messages.chat.send') ?></button>
    </form>
  <?php else: ?>
    <p class="muted messages-readonly"><?= te('messages.chat.readonly') ?></p>
  <?php endif; ?>
  <?php if ($contactId > 0): ?>
    <form method="post" class="messages-disconnect">
      <input type="hidden" name="action" value="unlink">
      <button type="submit"><?= te('messages.chat.unlink') ?></button>
    </form>
  <?php endif; ?>
  <form method="post" class="messages-disconnect">
    <input type="hidden" name="action" value="disconnect">
    <button type="submit"><?= te('messages.chat.disconnect') ?></button>
  </form>
</div>
