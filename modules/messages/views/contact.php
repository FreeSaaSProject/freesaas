<?php
declare(strict_types=1);
/** @var array<string,mixed> $contact */
/** @var list<array<string,mixed>> $links */
/** @var list<array<string,mixed>> $messages */
/** @var array<string,mixed>|null $selectedLink */
/** @var array<string,int> $caps */
/** @var array<string,mixed>|null $draft */
/** @var list<array<string,mixed>> $pending */
/** @var int $selectedChat */
/** @var string $replyTo */
/** @var string $error */
/** @var bool $canLoadOlder */
/** @var bool $searchOpen */
/** @var bool $searchJob */
/** @var string $searchQ */
/** @var array<string,mixed> $searchPlan */
/** @var list<string> $searchQueries */
/** @var list<int> $searchAccountIds */
/** @var string $searchError */
/** @var bool $catchUp */
/** @var bool $clientsOn */
/** @var bool $clientsCanCreate */
$searchOpen = !empty($searchOpen);
$catchUp = !empty($catchUp);
$searchJob = !empty($searchJob);
$searchQ = (string)($searchQ ?? '');
$searchPlan = is_array($searchPlan ?? null) ? $searchPlan : [];
$searchQueries = is_array($searchQueries ?? null) ? $searchQueries : [];
$searchAccountIds = is_array($searchAccountIds ?? null) ? $searchAccountIds : [];
$searchError = (string)($searchError ?? '');
$selectedChat = (int)($selectedChat ?? 0);
$canLoadOlder = !empty($canLoadOlder);
$caps = is_array($caps ?? null) ? $caps : [];
$pending = is_array($pending ?? null) ? $pending : [];
$replyTo = (string)($replyTo ?? '');
?>
<section class="page-head">
  <p class="lede"><?= te($selectedChat > 0 ? 'messages.contact.channel_lede' : 'messages.contact.lede') ?></p>
  <?php require __DIR__ . '/_chrome.php'; ?>
</section>
<?php if ($error !== ''): ?><p class="flash-error"><?= e($error) ?></p><?php endif; ?>
<p class="messages-channels">
  <a class="messages-channel<?= $selectedChat < 1 ? ' is-on' : '' ?>" href="/messages/contact/<?= (int)$contact['ID'] ?>"><?= te('messages.contact.tab_all') ?></a>
  <?php foreach ($links as $link): ?>
    <a class="messages-channel<?= (int)$link['CHAT_ID'] === $selectedChat ? ' is-on' : '' ?>" href="/messages/contact/<?= (int)$contact['ID'] ?>?chat_id=<?= (int)$link['CHAT_ID'] ?>">
      <?= MessagesUi::channelMark((string)$link['PROVIDER']) ?>
      <?= e(MessagesUi::channelLabel((string)$link['PROVIDER'])) ?>
    </a>
  <?php endforeach; ?>
  <a class="messages-channel" href="/messages/contact/<?= (int)$contact['ID'] ?>?find=1"><?= te('messages.contact.find') ?></a>
  <a class="messages-channel" href="/messages/contacts?tab=manage&amp;id=<?= (int)$contact['ID'] ?>"><?= te('messages.contacts.tab.manage') ?></a>
</p>
<?php if (!empty($clientsOn) && (int)($contact['CLIENT_ID'] ?? 0) < 1 && !empty($clientsCanCreate)): ?>
  <form method="post" class="messages-inline">
    <input type="hidden" name="action" value="contact_create_client">
    <button type="submit"><?= te('messages.contact.client_create') ?></button>
  </form>
<?php endif; ?>
<?php if ($searchOpen): ?>
  <p class="muted"><?= te('messages.find.lede') ?></p>
  <?php
    $searchAction = '/messages/contact/' . (int)$contact['ID'];
    $searchHidden = ['find' => '1'];
    $searchCustom = true;
    require __DIR__ . '/_search_plan.php';
  ?>
<?php endif; ?>
<?php if ($searchJob): ?>
  <div class="messages-app" data-messages-search data-has-rows="0">
    <p class="messages-empty" id="messages-search-empty" hidden><?= te('messages.find.empty') ?></p>
    <div id="messages-found"></div>
    <?php
      $searchAccountId = count($searchAccountIds) === 1 ? (int)$searchAccountIds[0] : 0;
      $searchContactId = (int)$contact['ID'];
      require __DIR__ . '/_search_job.php';
    ?>
  </div>
<?php endif; ?>
<?php if ($catchUp): ?>
  <p class="messages-catchup muted" id="messages-photos-status"><?= te('messages.chat.catchup') ?></p>
  <div id="messages-photos-overlay" hidden></div>
  <script>
    window.MESSAGES_CSRF = <?= json_encode(class_exists('Csrf', false) ? Csrf::token() : '', JSON_UNESCAPED_UNICODE) ?>;
    window.MESSAGES_PHOTOS = <?= json_encode([
        'chat_id' => $selectedChat,
        'failed' => t('messages.err.photos'),
    ], JSON_UNESCAPED_UNICODE) ?>;
  </script>
<?php endif; ?>
<?php if ($selectedChat > 0 && $canLoadOlder): ?>
  <form method="post" class="messages-older" data-history-job action="/messages/chat/<?= $selectedChat ?>">
    <input type="hidden" name="action" value="history">
    <input type="hidden" name="chat_id" value="<?= $selectedChat ?>">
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
    <?php
      $provider = (string)($message['PROVIDER'] ?? ($selectedLink['PROVIDER'] ?? ''));
      $chatId = (int)($message['CHAT_ID'] ?? $selectedChat);
    ?>
    <li class="messages-bubble messages-<?= e((string)$message['DIRECTION']) ?><?= !empty($message['DELETED']) ? ' is-deleted' : '' ?>">
      <div class="messages-meta">
        <?php if ($selectedChat < 1): ?>
          <?= MessagesUi::channelMark($provider) ?> <?= e(MessagesUi::channelLabel($provider)) ?> ·
        <?php endif; ?>
        <?php
          $who = trim((string)($message['SENDER_NAME'] ?? ''));
          $groupish = in_array((string)($message['KIND'] ?? ''), ['group', 'channel', 'bot'], true);
          if ($who === '' && $groupish && (string)($message['DIRECTION'] ?? '') !== 'out' && trim((string)($message['SENDER_EXT'] ?? '')) !== '') {
              $who = t('messages.chat.unknown_sender');
          }
        ?>
        <?php if ($who !== ''): ?><?= e($who) ?> · <?php endif; ?><?= e(date('Y-m-d H:i', (int)$message['SENT_AT'])) ?>
      </div>
      <?php if (!empty($message['FORWARDED'])): ?>
        <?php $forwardFrom = trim((string)($message['FORWARD_FROM'] ?? '')); ?>
        <div class="messages-forward muted"><?= $forwardFrom !== '' ? te('messages.chat.forwarded_from', ['name' => $forwardFrom]) : te('messages.chat.forwarded') ?></div>
      <?php endif; ?>
      <?php foreach (is_array($message['photos'] ?? null) ? $message['photos'] : [] as $photo): ?>
        <a class="messages-photo" href="<?= e((string)$photo['url']) ?>" target="_blank" rel="noopener">
          <img src="<?= e((string)$photo['url']) ?>?thumb=1" alt="<?= te('messages.chat.photo') ?>" loading="lazy">
        </a>
      <?php endforeach; ?>
      <?php if (empty($message['photos']) && (string)($message['TEXT'] ?? '') === '[attachment]'): ?>
        <div class="messages-photo-wait muted"><?= te('messages.chat.photo_loading') ?></div>
      <?php elseif (empty($message['photos']) || (string)$message['TEXT'] !== '[attachment]'): ?>
      <div class="messages-bubble-text"><?= !empty($message['DELETED']) ? te('messages.chat.deleted') : MessagesIngest::readableHtml((string)$message['TEXT']) ?></div>
      <?php endif; ?>
      <?php if ((int)($message['mail_id'] ?? 0) > 0): ?>
        <a href="/mail/inbox/<?= (int)$message['mail_id'] ?>"><?= te('messages.contact.open_mail') ?></a>
      <?php elseif ($selectedChat < 1 && $chatId > 0): ?>
        <a href="/messages/contact/<?= (int)$contact['ID'] ?>?chat_id=<?= $chatId ?>&amp;reply_to=<?= e(rawurlencode((string)$message['EXT_ID'])) ?>"><?= te('messages.chat.reply') ?></a>
      <?php elseif ($selectedChat > 0 && !empty($caps['reply'])): ?>
        <a href="/messages/contact/<?= (int)$contact['ID'] ?>?chat_id=<?= $selectedChat ?>&amp;reply_to=<?= e(rawurlencode((string)$message['EXT_ID'])) ?>"><?= te('messages.chat.reply') ?></a>
      <?php endif; ?>
    </li>
  <?php endforeach; ?>
</ol>
<?php foreach ($pending as $row): ?>
  <p class="muted messages-pending"><?= te('messages.outbox.status.' . (int)$row['STATUS']) ?><?php $why = trim((string)($row['ERROR'] ?? '')); if ($why !== '' && (int)$row['STATUS'] === MessagesOutbox::FAILED && in_array($why, ['send_disabled', 'send_failed', 'unknown_chat', 'empty', 'not_signed_in'], true)): ?> · <?= te('messages.outbox.error.' . $why) ?><?php endif; ?>: <?= e((string)$row['TEXT']) ?></p>
<?php endforeach; ?>
<?php if ($selectedChat > 0): ?>
  <form method="post" class="messages-disconnect">
    <input type="hidden" name="action" value="unlink">
    <input type="hidden" name="chat_id" value="<?= $selectedChat ?>">
    <button type="submit"><?= te('messages.chat.unlink') ?></button>
  </form>
<?php endif; ?>
<?php if ($selectedChat > 0 && !empty($caps['send']) && Auth::can('messages.send')): ?>
  <form method="post" class="messages-compose">
    <input type="hidden" name="action" value="send">
    <input type="hidden" name="chat_id" value="<?= $selectedChat ?>">
    <?php if ($replyTo !== ''): ?>
      <input type="hidden" name="reply_to" value="<?= e($replyTo) ?>">
      <p class="muted"><?= te('messages.chat.reply_to') ?> <?= e($replyTo) ?></p>
    <?php endif; ?>
    <textarea name="text" rows="3" required placeholder="<?= te('messages.chat.placeholder') ?>"><?= e((string)($draft['TEXT'] ?? '')) ?></textarea>
    <div class="page-actions"><button type="submit" class="btn-primary"><?= te('messages.chat.send') ?></button></div>
  </form>
<?php elseif ($selectedChat > 0): ?>
  <p class="muted messages-readonly"><?= te('messages.chat.readonly') ?></p>
<?php else: ?>
  <p class="muted"><?= te('messages.contact.reply_hint') ?></p>
<?php endif; ?>
