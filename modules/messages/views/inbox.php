<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $chats */
/** @var list<array<string,mixed>> $rows */
/** @var list<array<string,mixed>> $accounts */
/** @var list<array<string,mixed>> $hits */
/** @var list<array<string,mixed>> $found */
/** @var array<string,mixed> $filter */
/** @var bool $searchJob */
/** @var array<string,mixed> $searchPlan */
/** @var list<string> $searchQueries */
/** @var list<int> $searchAccountIds */
/** @var string $searchError */
$searchJob = !empty($searchJob);
$searchPlan = is_array($searchPlan ?? null) ? $searchPlan : [];
$searchQueries = is_array($searchQueries ?? null) ? $searchQueries : [];
$searchAccountIds = is_array($searchAccountIds ?? null) ? $searchAccountIds : [];
$searchError = (string)($searchError ?? '');
?>
<div class="messages-app"<?= $searchJob ? ' data-messages-search data-has-rows="' . ($rows !== [] ? '1' : '0') . '"' : '' ?>>
  <header class="messages-app-head">
    <h1><?= te('messages.inbox.heading') ?></h1>
    <p class="muted"><?= te('messages.inbox.lede') ?></p>
  </header>
  <?php require __DIR__ . '/_chrome.php'; ?>
  <form class="messages-filters" method="get" action="/messages">
    <?php if (MessagesOwner::viewingOther()): ?><input type="hidden" name="owner_id" value="<?= (int)MessagesOwner::userId() ?>"><?php endif; ?>
    <input type="search" name="q" value="<?= e((string)$filter['q']) ?>" placeholder="<?= te('messages.inbox.search') ?>">
    <label class="messages-check"><input type="checkbox" name="unread" value="1"<?= !empty($filter['unread']) ? ' checked' : '' ?>> <?= te('messages.inbox.unread') ?></label>
    <select name="kind">
      <option value=""><?= te('messages.kind.any') ?></option>
      <?php foreach (['direct', 'group', 'bot', 'channel'] as $kind): ?>
        <option value="<?= e($kind) ?>"<?= (string)$filter['kind'] === $kind ? ' selected' : '' ?>><?= te('messages.kind.' . $kind) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="account_id">
      <option value="0"><?= te('messages.account.any') ?></option>
      <?php foreach ($accounts as $account): ?>
        <option value="<?= (int)$account['ID'] ?>"<?= (int)$filter['account_id'] === (int)$account['ID'] ? ' selected' : '' ?>><?= e(MessagesUi::accountLabel($account, $accounts)) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit"><?= te('messages.inbox.apply') ?></button>
  </form>
  <?php if ((string)$filter['q'] !== ''): ?>
    <?php
      $searchQ = (string)$filter['q'];
      $searchAction = '/messages';
      $searchHidden = MessagesOwner::viewingOther() ? ['owner_id' => (string)MessagesOwner::userId()] : [];
      if (!empty($filter['unread'])) {
          $searchHidden['unread'] = '1';
      }
      if ((string)$filter['kind'] !== '') {
          $searchHidden['kind'] = (string)$filter['kind'];
      }
      if ((int)$filter['account_id'] > 0) {
          $searchHidden['account_id'] = (string)(int)$filter['account_id'];
      }
      require __DIR__ . '/_search_plan.php';
    ?>
  <?php endif; ?>
  <?php if ($rows === [] && (string)$filter['q'] === ''): ?>
    <p class="messages-empty"><?= te('messages.inbox.empty') ?></p>
  <?php elseif ($rows === [] && $searchJob): ?>
    <p class="messages-empty" id="messages-search-empty" hidden><?= te('messages.inbox.search_empty') ?></p>
  <?php endif; ?>
  <?php if ($rows !== []): ?>
    <ul class="messages-chats">
      <?php foreach ($rows as $row): ?>
        <?php $unread = (int)$row['unread']; ?>
        <li>
          <a class="messages-chat-row<?= $unread > 0 ? ' is-unread' : '' ?>" href="<?= e((string)$row['href']) ?>">
            <span class="messages-marks">
              <?php foreach ($row['channels'] as $channel): ?>
                <?= MessagesUi::channelMark((string)$channel['provider']) ?>
              <?php endforeach; ?>
            </span>
            <span class="messages-chat-main">
              <span class="messages-chat-top">
                <strong><?= e((string)$row['title']) ?></strong>
                <time><?= e(MessagesUi::listTime((int)$row['last_at'])) ?></time>
              </span>
              <span class="messages-chat-bottom">
                <span class="messages-chat-preview"><?= e((string)$row['preview']) ?></span>
                <?php if ($unread > 0): ?><span class="messages-unread"><?= $unread ?></span><?php endif; ?>
              </span>
            </span>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <div id="messages-found"></div>
  <?php if ($searchJob): ?>
    <?php
    $searchQ = (string)$filter['q'];
    $searchAccountId = count($searchAccountIds) === 1 ? (int)$searchAccountIds[0] : (int)$filter['account_id'];
    require __DIR__ . '/_search_job.php';
    ?>
  <?php endif; ?>
  <?php if ($hits !== []): ?>
    <h2 class="messages-hits-title"><?= te('messages.inbox.hits') ?></h2>
    <ul class="messages-chats">
      <?php foreach ($hits as $hit): ?>
        <li>
          <a class="messages-chat-row" href="/messages/chat/<?= (int)$hit['CHAT_ID'] ?>">
            <?= MessagesUi::channelMark((string)($hit['PROVIDER'] ?? '')) ?>
            <span class="messages-chat-main">
              <span class="messages-chat-top"><strong><?= e((string)$hit['CHAT_TITLE']) ?></strong></span>
              <span class="messages-chat-preview"><?= e(mb_substr(MessagesIngest::plainText((string)$hit['TEXT']), 0, 140, 'UTF-8')) ?></span>
            </span>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div>
