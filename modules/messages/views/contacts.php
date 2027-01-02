<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $contacts */
/** @var list<list<array<string,mixed>>> $duplicateGroups */
/** @var int $phoneNames */
/** @var string $tab */
/** @var string $scope */
/** @var string $q */
$scope = (string)($scope ?? 'chats');
/** @var string $error */
/** @var string $importFlash */
/** @var array<string,mixed>|null $bulkFlash */
/** @var array<string,mixed>|null $manage */
/** @var list<array<string,mixed>> $manageLinks */
/** @var list<array<string,mixed>> $manageDuplicates */
/** @var list<array<string,mixed>> $others */
/** @var list<array{id:int,name:string,tel:string}> $clientChoices */
/** @var array<string,mixed>|null $linkedClient */
/** @var string $clientQuery */
/** @var bool $clientsOn */
/** @var bool $clientsCanCreate */
$importFlash = (string)($importFlash ?? '');
$listId = 'messages_contacts';
$actionUrl = '/messages/contacts?tab=list&scope=' . rawurlencode($scope) . ($q !== '' ? '&q=' . rawurlencode($q) : '');
$tabs = [
    'list' => 'messages.contacts.tab.list',
    'add' => 'messages.contacts.tab.add',
    'manage' => 'messages.contacts.tab.manage',
    'merge' => 'messages.contacts.tab.merge',
    'import' => 'messages.contacts.tab.import',
];
?>
<section class="page-head">
  <p class="lede"><?= te('messages.contacts.lede') ?></p>
  <?php require __DIR__ . '/_chrome.php'; ?>
</section>
<?php if ($error !== ''): ?><p class="flash-error"><?= e($error) ?></p><?php endif; ?>
<?php if ($importFlash !== ''): ?><p class="flash-ok"><?= e($importFlash) ?></p><?php endif; ?>
<?php if (is_array($bulkFlash ?? null)): ?><?= BulkActions::flashHtml($bulkFlash) ?><?php endif; ?>
<nav class="section-settings-tabs" aria-label="<?= te('messages.contacts.title') ?>">
  <?php foreach ($tabs as $id => $key): ?>
    <a href="/messages/contacts?tab=<?= e($id) ?><?= $id === 'list' ? '&amp;scope=' . e($scope) : '' ?>"<?= $tab === $id ? ' aria-current="page"' : '' ?>><?= te($key) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'list' || ($tab === 'manage' && !is_array($manage))): ?>
  <?php if ($tab === 'list'): ?>
    <nav class="section-settings-tabs" aria-label="<?= te('messages.contacts.scope') ?>">
      <a href="/messages/contacts?scope=chats<?= $q !== '' ? '&amp;q=' . e(rawurlencode($q)) : '' ?>"<?= $scope === 'chats' ? ' aria-current="page"' : '' ?>><?= te('messages.contacts.scope.chats') ?></a>
      <a href="/messages/contacts?scope=all<?= $q !== '' ? '&amp;q=' . e(rawurlencode($q)) : '' ?>"<?= $scope === 'all' ? ' aria-current="page"' : '' ?>><?= te('messages.contacts.scope.all') ?></a>
    </nav>
  <?php endif; ?>
  <form method="get" class="messages-filters">
    <input type="hidden" name="tab" value="<?= e($tab === 'manage' ? 'manage' : 'list') ?>">
    <?php if ($tab === 'list'): ?><input type="hidden" name="scope" value="<?= e($scope) ?>"><?php endif; ?>
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('messages.find.placeholder') ?>">
    <button type="submit"><?= te('messages.inbox.apply') ?></button>
    <a href="/messages/find<?= $q !== '' ? '?q=' . e(rawurlencode($q)) : '' ?>"><?= te('messages.find.title') ?></a>
  </form>
  <?php if ($tab === 'list' && $scope === 'chats'): ?>
    <p class="muted"><?= te('messages.contacts.scope.chats_lede') ?></p>
  <?php endif; ?>
  <?php if ($tab === 'list' && $phoneNames > 0): ?>
    <form method="post" class="messages-filters">
      <input type="hidden" name="action" value="names_refresh">
      <p class="muted"><?= te('messages.contacts.phone_names', ['n' => (string)$phoneNames]) ?></p>
      <button type="submit"><?= te('messages.contacts.names_refresh') ?></button>
    </form>
  <?php endif; ?>
  <?php if ($tab === 'manage'): ?>
    <p class="muted"><?= te('messages.contacts.manage_lede') ?></p>
  <?php endif; ?>
  <?php if ($contacts === []): ?>
    <p class="muted"><?= te($tab === 'list' && $scope === 'chats' ? 'messages.contacts.empty_chats' : 'messages.contacts.empty') ?></p>
    <?php if ($tab === 'list' && $scope === 'chats'): ?>
      <p><a href="/messages/contacts?scope=all"><?= te('messages.contacts.scope.all') ?></a> · <a href="/messages/find"><?= te('messages.find.title') ?></a></p>
    <?php endif; ?>
  <?php else: ?>
    <?= BulkActions::beginForm($listId, $actionUrl) ?>
    <?= BulkActions::bar($listId) ?>
    <div class="table-wrap">
      <table class="data">
        <thead>
          <tr>
            <?= BulkActions::th($listId) ?>
            <th><?= te('messages.contact.name') ?></th>
            <th><?= te('messages.contact.phone') ?></th>
            <th><?= te('messages.contact.email') ?></th>
            <th><?= te('messages.contacts.col.channels') ?></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($contacts as $contact): ?>
          <tr>
            <?= BulkActions::td($listId, (int)$contact['ID']) ?>
            <td><a href="/messages/contact/<?= (int)$contact['ID'] ?>"><?= e((string)$contact['NAME']) ?></a></td>
            <td><?= e((string)($contact['PHONE'] ?? '')) ?></td>
            <td><?= e((string)($contact['EMAIL'] ?? '')) ?></td>
            <td>
              <span class="messages-marks">
                <?php foreach (is_array($contact['channels'] ?? null) ? $contact['channels'] : [] as $channel): ?>
                  <?= MessagesUi::channelMark((string)$channel['provider']) ?>
                <?php endforeach; ?>
              </span>
            </td>
            <td><a href="/messages/contacts?tab=manage&amp;id=<?= (int)$contact['ID'] ?>"><?= te('messages.contacts.tab.manage') ?></a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?= BulkActions::endForm($listId) ?>
  <?php endif; ?>

<?php elseif ($tab === 'add'): ?>
  <form method="post" class="messages-filters">
    <input type="hidden" name="action" value="contact_save">
    <input type="text" name="name" required placeholder="<?= te('messages.contact.name') ?>">
    <input type="text" name="phone" placeholder="<?= te('messages.contact.phone') ?>">
    <input type="email" name="email" placeholder="<?= te('messages.contact.email') ?>">
    <input type="text" name="note" placeholder="<?= te('messages.contact.note') ?>">
    <button type="submit"><?= te('messages.contact.add') ?></button>
  </form>

<?php elseif ($tab === 'manage' && is_array($manage)): ?>
  <p class="muted"><?= te('messages.contacts.manage_lede') ?></p>
  <p><a href="/messages/contact/<?= (int)$manage['ID'] ?>"><?= te('messages.contact.open') ?></a></p>
  <form method="post" class="messages-filters">
    <input type="hidden" name="action" value="contact_save">
    <input type="hidden" name="id" value="<?= (int)$manage['ID'] ?>">
    <input type="text" name="name" value="<?= e((string)$manage['NAME']) ?>" required>
    <input type="text" name="phone" value="<?= e((string)($manage['PHONE'] ?? '')) ?>" placeholder="<?= te('messages.contact.phone') ?>">
    <input type="email" name="email" value="<?= e((string)($manage['EMAIL'] ?? '')) ?>" placeholder="<?= te('messages.contact.email') ?>">
    <input type="text" name="note" value="<?= e((string)$manage['NOTE']) ?>" placeholder="<?= te('messages.contact.note') ?>">
    <button type="submit"><?= te('messages.contact.save') ?></button>
  </form>
  <p class="messages-channels">
    <?php foreach ($manageLinks as $link): ?>
      <a class="messages-channel" href="/messages/contact/<?= (int)$manage['ID'] ?>?chat_id=<?= (int)$link['CHAT_ID'] ?>">
        <?= MessagesUi::channelMark((string)$link['PROVIDER']) ?>
        <?= e(MessagesUi::channelLabel((string)$link['PROVIDER'])) ?>
      </a>
      <form method="post" class="messages-inline">
        <input type="hidden" name="action" value="contact_split">
        <input type="hidden" name="id" value="<?= (int)$manage['ID'] ?>">
        <input type="hidden" name="link_id" value="<?= (int)$link['ID'] ?>">
        <button type="submit"><?= te('messages.contact.split') ?></button>
      </form>
      <?php if ((int)$link['CHAT_ID'] > 0): ?>
        <form method="post" class="messages-inline">
          <input type="hidden" name="action" value="contact_unlink">
          <input type="hidden" name="id" value="<?= (int)$manage['ID'] ?>">
          <input type="hidden" name="chat_id" value="<?= (int)$link['CHAT_ID'] ?>">
          <button type="submit"><?= te('messages.chat.unlink') ?></button>
        </form>
      <?php endif; ?>
    <?php endforeach; ?>
  </p>
  <?php if ($manageDuplicates !== []): ?>
    <p class="muted"><?= te('messages.contact.duplicates') ?></p>
    <ul>
      <?php foreach ($manageDuplicates as $dup): ?>
        <li>
          <a href="/messages/contacts?tab=manage&amp;id=<?= (int)$dup['ID'] ?>"><?= e((string)$dup['NAME']) ?></a>
          <form method="post" class="messages-inline">
            <input type="hidden" name="action" value="contact_merge">
            <input type="hidden" name="keep_id" value="<?= (int)$manage['ID'] ?>">
            <input type="hidden" name="drop_id" value="<?= (int)$dup['ID'] ?>">
            <button type="submit"><?= te('messages.contact.merge') ?></button>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php if (count($others) > 1): ?>
    <form method="post" class="messages-filters">
      <input type="hidden" name="action" value="contact_merge">
      <input type="hidden" name="keep_id" value="<?= (int)$manage['ID'] ?>">
      <label><?= te('messages.contact.drop') ?>
        <select name="drop_id" required>
          <?php foreach ($others as $other): ?>
            <?php if ((int)$other['ID'] === (int)$manage['ID']) { continue; } ?>
            <option value="<?= (int)$other['ID'] ?>"><?= e((string)$other['NAME']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <button type="submit"><?= te('messages.contact.merge') ?></button>
    </form>
  <?php endif; ?>
  <?php if ($clientsOn): ?>
    <p><?= te('messages.contact.client') ?></p>
    <?php if ((int)$manage['CLIENT_ID'] < 1 && !empty($clientsCanCreate)): ?>
      <form method="post" class="messages-inline">
        <input type="hidden" name="action" value="contact_create_client">
        <input type="hidden" name="id" value="<?= (int)$manage['ID'] ?>">
        <button type="submit"><?= te('messages.contact.client_create') ?></button>
      </form>
    <?php endif; ?>
    <form method="get" class="messages-filters">
      <input type="hidden" name="tab" value="manage">
      <input type="hidden" name="id" value="<?= (int)$manage['ID'] ?>">
      <input type="search" name="client_q" value="<?= e($clientQuery) ?>" placeholder="<?= te('messages.contact.client_search') ?>">
      <button type="submit"><?= te('messages.inbox.apply') ?></button>
    </form>
    <?php if ($clientQuery !== '' && $clientChoices === []): ?>
      <p class="muted"><?= te('messages.contact.client_empty') ?></p>
    <?php endif; ?>
    <?php if (is_array($linkedClient)): ?>
      <p><?= te('messages.contact.client') ?>: <?= e((string)($linkedClient['name'] ?? $linkedClient['NAME'] ?? '')) ?></p>
    <?php endif; ?>
    <?php foreach ($clientChoices as $choice): ?>
      <form method="post" class="messages-inline">
        <input type="hidden" name="action" value="contact_link_client">
        <input type="hidden" name="id" value="<?= (int)$manage['ID'] ?>">
        <input type="hidden" name="client_id" value="<?= (int)$choice['id'] ?>">
        <button type="submit"><?= e($choice['name']) ?><?= $choice['tel'] !== '' ? ' · ' . e($choice['tel']) : '' ?></button>
      </form>
    <?php endforeach; ?>
    <?php if ((int)$manage['CLIENT_ID'] > 0): ?>
      <form method="post" class="messages-inline">
        <input type="hidden" name="action" value="contact_link_client">
        <input type="hidden" name="id" value="<?= (int)$manage['ID'] ?>">
        <input type="hidden" name="client_id" value="0">
        <button type="submit"><?= te('messages.contact.unlink') ?></button>
      </form>
    <?php endif; ?>
  <?php endif; ?>
  <?= EntityDelete::form($listId, (int)$manage['ID'], ['return' => '/messages/contacts']) ?>

<?php elseif ($tab === 'merge'): ?>
  <p class="muted"><?= te('messages.contacts.merge_lede') ?></p>
  <?php if ($duplicateGroups === []): ?>
    <p class="muted"><?= te('messages.contacts.merge_empty') ?></p>
  <?php else: ?>
    <?php foreach ($duplicateGroups as $group): ?>
      <section class="card messages-settings-card">
        <ul class="messages-list">
          <?php foreach ($group as $row): ?>
            <li><a href="/messages/contacts?tab=manage&amp;id=<?= (int)$row['ID'] ?>"><?= e((string)$row['NAME']) ?></a></li>
          <?php endforeach; ?>
        </ul>
        <?php
          $keep = $group[0];
          foreach ($group as $row) {
              if (!MessagesContacts::looksLikePhone((string)$row['NAME'])) {
                  $keep = $row;
                  break;
              }
          }
        ?>
        <?php foreach ($group as $row): ?>
          <?php if ((int)$row['ID'] === (int)$keep['ID']) { continue; } ?>
          <form method="post" class="messages-inline">
            <input type="hidden" name="action" value="contact_merge">
            <input type="hidden" name="keep_id" value="<?= (int)$keep['ID'] ?>">
            <input type="hidden" name="drop_id" value="<?= (int)$row['ID'] ?>">
            <button type="submit"><?= te('messages.contacts.merge_into', ['keep' => (string)$keep['NAME'], 'drop' => (string)$row['NAME']]) ?></button>
          </form>
        <?php endforeach; ?>
      </section>
    <?php endforeach; ?>
  <?php endif; ?>
  <?php if (count($contacts) > 1): ?>
    <h2><?= te('messages.contacts.merge_manual') ?></h2>
    <form method="post" class="messages-filters">
      <input type="hidden" name="action" value="contact_merge">
      <label><?= te('messages.contact.keep') ?>
        <select name="keep_id" required>
          <?php foreach ($contacts as $contact): ?>
            <option value="<?= (int)$contact['ID'] ?>"><?= e((string)$contact['NAME']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label><?= te('messages.contact.drop') ?>
        <select name="drop_id" required>
          <?php foreach ($contacts as $contact): ?>
            <option value="<?= (int)$contact['ID'] ?>"><?= e((string)$contact['NAME']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <button type="submit"><?= te('messages.contact.merge') ?></button>
    </form>
  <?php endif; ?>

<?php elseif ($tab === 'import'): ?>
  <p class="muted"><?= te('messages.contacts.import_lede') ?></p>
  <form method="post" class="messages-filters" enctype="multipart/form-data">
    <input type="hidden" name="action" value="contact_import">
    <input type="file" name="book" accept=".vcf,.csv,text/vcard,text/csv" required>
    <button type="submit"><?= te('messages.contacts.import') ?></button>
  </form>
<?php endif; ?>
