<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $found */
/** @var string $q */
$found = is_array($found ?? null) ? $found : [];
$q = (string)($q ?? '');
$canConnect = false;
foreach ($found as $person) {
    foreach (is_array($person['channels'] ?? null) ? $person['channels'] : [] as $channel) {
        if ((int)($channel['chat_id'] ?? 0) < 1) {
            $canConnect = true;
            break 2;
        }
    }
}
?>
<?php if ($found !== []): ?>
  <h2 class="messages-hits-title"><?= te('messages.inbox.found') ?></h2>
  <form id="messages-connect" class="messages-connect" data-messages-connect>
    <?= Csrf::field() ?>
    <input type="hidden" name="q" value="<?= e($q) ?>">
    <?php if ($canConnect): ?>
      <div class="messages-connect-bar">
        <p class="muted"><?= te('messages.find.pick') ?></p>
        <button type="submit"><?= te('messages.find.connect') ?></button>
      </div>
    <?php endif; ?>
    <ul class="messages-chats">
      <?php foreach ($found as $index => $person): ?>
        <?php $contactId = (int)($person['contact_id'] ?? 0); ?>
        <li class="messages-find-person" data-person="<?= (int)$index ?>">
          <div class="messages-chat-row">
            <span class="messages-marks">
              <?php foreach ($person['channels'] as $channel): ?>
                <?= MessagesUi::channelMark((string)$channel['provider']) ?>
              <?php endforeach; ?>
            </span>
            <span class="messages-chat-main">
              <span class="messages-chat-top"><strong><?= e((string)$person['name']) ?></strong></span>
              <?php if (trim((string)($person['phone'] ?? '')) !== ''): ?>
                <span class="messages-chat-preview"><?= e((string)$person['phone']) ?></span>
              <?php endif; ?>
              <label class="messages-find-bind">
                <span><?= te('messages.find.contact') ?></span>
                <select name="contact_id[<?= (int)$index ?>]" data-contact-for="<?= (int)$index ?>">
                  <option value="0"><?= te('messages.find.contact_new') ?></option>
                  <?php foreach (is_array($person['contact_choices'] ?? null) ? $person['contact_choices'] : [] as $contact): ?>
                    <option value="<?= (int)$contact['ID'] ?>"<?= $contactId === (int)$contact['ID'] ? ' selected' : '' ?>><?= e((string)$contact['NAME']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <?php if ($contactId > 0): ?>
                <span class="messages-chat-preview"><a href="/messages/contact/<?= $contactId ?>"><?= te('messages.find.contact_open', ['name' => (string)($person['contact_name'] ?? '')]) ?></a></span>
              <?php endif; ?>
            </span>
          </div>
          <div class="messages-find-channels">
            <?php foreach ($person['channels'] as $channel): ?>
              <?php
                $chatTitle = trim((string)($channel['title'] ?? ''));
                if ($chatTitle === '') {
                    $chatTitle = (string)$person['name'];
                }
                $chatKind = (string)($channel['kind'] ?? 'direct');
                if (!in_array($chatKind, ['direct', 'group', 'bot', 'channel'], true)) {
                    $chatKind = 'direct';
                }
                $chatUser = ltrim(trim((string)($channel['username'] ?? '')), '@');
                $chatLabel = $chatTitle . ' · ' . t('messages.kind.' . $chatKind);
                if ($chatUser !== '') {
                    $chatLabel .= ' · @' . $chatUser;
                }
              ?>
              <?php if ((int)$channel['chat_id'] > 0): ?>
                <a class="messages-channel is-on" href="/messages/chat/<?= (int)$channel['chat_id'] ?>">
                  <?= MessagesUi::channelMark((string)$channel['provider']) ?>
                  <?= e((string)$channel['label']) ?> · <?= e($chatLabel) ?>
                </a>
              <?php else: ?>
                <label class="messages-pick messages-find-hit">
                  <input type="checkbox" data-connect-pick data-person="<?= (int)$index ?>"
                    data-account-id="<?= (int)$channel['account_id'] ?>"
                    data-peer-ext="<?= e((string)$channel['peer_ext']) ?>"
                    data-chat-ext="<?= e((string)($channel['chat_ext'] ?? '')) ?>"
                    data-kind="<?= e($chatKind) ?>"
                    data-name="<?= e($chatTitle) ?>"
                    data-phone="<?= e((string)($person['phone'] ?? '')) ?>">
                  <?= MessagesUi::channelMark((string)$channel['provider']) ?>
                  <span><?= e((string)$channel['label']) ?> · <?= e($chatLabel) ?></span>
                </label>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  </form>
<?php endif; ?>
