<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var string $q */
/** @var string $message */
/** @var string $error */
/** @var int $untitled */
/** @var int $edit_id */
?>
<?php if ($message !== ''): ?>
  <p class="flash ok"><?= e($message) ?></p>
<?php endif; ?>
<?php if ($error !== ''): ?>
  <p class="flash err"><?= e($error) ?></p>
<?php endif; ?>

<p class="lede"><?= te('bots.chats.lede') ?></p>

<div class="page-actions">
  <form method="get" class="filters">
    <label><?= te('bots.chats.filter_q') ?>
      <input type="search" name="q" value="<?= e($q) ?>">
    </label>
    <button type="submit"><?= te('bots.chats.filter') ?></button>
  </form>
  <?php if ($untitled > 0): ?>
    <form method="post">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="resolve">
      <button type="submit" class="btn-secondary"><?= te('bots.chats.resolve') ?></button>
    </form>
  <?php endif; ?>
</div>
<?php if ($untitled > 0): ?>
  <p class="muted"><?= te('bots.chats.untitled', ['n' => (string)$untitled]) ?></p>
<?php endif; ?>

<details class="card">
  <summary><?= te('bots.chats.add') ?></summary>
  <form method="post" class="form-grid">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="save">
    <label><?= te('bots.chats.col.platform') ?>
      <select name="platform">
        <option value="max">Max</option>
        <option value="telegram">Telegram</option>
      </select>
    </label>
    <label><?= te('bots.chats.col.chat_id') ?>
      <input type="text" name="chat_id" required placeholder="-123…">
    </label>
    <label><?= te('bots.chats.col.title') ?>
      <input type="text" name="title">
    </label>
    <label><?= te('bots.chats.col.purpose') ?>
      <input type="text" name="purpose">
    </label>
    <label><?= te('bots.chats.col.description') ?>
      <input type="text" name="description">
    </label>
    <label class="checkbox">
      <input type="checkbox" name="enabled" value="1" checked>
      <?= te('bots.chats.col.enabled') ?>
    </label>
    <button type="submit" class="btn-primary"><?= te('bots.chats.save') ?></button>
  </form>
</details>

<?php if ($items === []): ?>
  <p class="muted"><?= te('bots.chats.empty') ?></p>
<?php else: ?>
  <table class="data">
    <thead>
      <tr>
        <th><?= te('bots.chats.col.platform') ?></th>
        <th><?= te('bots.chats.col.title') ?></th>
        <th><?= te('bots.chats.col.chat_id') ?></th>
        <th><?= te('bots.chats.col.purpose') ?></th>
        <th><?= te('bots.chats.col.enabled') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $row): $editing = $edit_id === (int)$row['id']; ?>
        <tr>
          <td><?= e((string)$row['platform'] === 'max' ? 'MAX' : 'Telegram') ?></td>
          <td>
            <?php if ($editing): ?>
              <form method="post" class="bots-chat-edit">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                <label><?= te('bots.chats.col.title') ?>
                  <input type="text" name="title" value="<?= e((string)$row['title']) ?>" autofocus>
                </label>
                <label><?= te('bots.chats.col.purpose') ?>
                  <input type="text" name="purpose" value="<?= e((string)$row['purpose']) ?>">
                </label>
                <label><?= te('bots.chats.col.description') ?>
                  <input type="text" name="description" value="<?= e((string)$row['description']) ?>">
                </label>
                <div class="page-actions">
                  <button type="submit" class="btn-primary"><?= te('bots.chats.save') ?></button>
                  <a href="/bots/chats<?= $q !== '' ? '?q=' . rawurlencode($q) : '' ?>"><?= te('core.common.cancel') ?></a>
                </div>
              </form>
            <?php elseif ($row['title'] !== ''): ?>
              <?= e((string)$row['title']) ?>
            <?php else: ?>
              <span class="muted"><?= te('bots.chats.no_title') ?></span>
            <?php endif; ?>
          </td>
          <td><code><?= e((string)$row['chat_id']) ?></code></td>
          <td><?= $editing ? '' : e((string)$row['purpose']) ?></td>
          <td><?= !empty($row['enabled']) ? te('bots.chats.yes') : te('bots.chats.no') ?></td>
          <td class="row-actions">
            <?php if (!$editing): ?>
              <a class="btn-ghost btn-sm" href="/bots/chats?edit=<?= (int)$row['id'] ?><?= $q !== '' ? '&amp;q=' . rawurlencode($q) : '' ?>"><?= te('core.common.edit') ?></a>
            <?php endif; ?>
            <form method="post" class="inline">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
              <input type="hidden" name="enabled" value="<?= !empty($row['enabled']) ? '0' : '1' ?>">
              <button type="submit"><?= !empty($row['enabled']) ? te('bots.chats.disable') : te('bots.chats.enable') ?></button>
            </form>
            <form method="post" class="inline" onsubmit="return confirm(<?= json_encode(t('bots.chats.confirm_delete'), JSON_UNESCAPED_UNICODE) ?>);">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
              <button type="submit" class="danger"><?= te('bots.chats.delete') ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
