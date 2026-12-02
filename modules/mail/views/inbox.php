<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $q */
/** @var string $seen */
$q = (string)($q ?? '');
$seen = (string)($seen ?? '');
?>
<section class="page-head">
  <p class="lede"><?= te('mail.inbox.lede') ?></p>
  <form method="get" class="filters-row" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:end" data-auto-filter>
    <label><?= te('mail.inbox.filter_seen') ?>
      <select name="seen" data-auto-submit>
        <option value=""><?= te('mail.inbox.seen_all') ?></option>
        <option value="0"<?= $seen === '0' ? ' selected' : '' ?>><?= te('mail.inbox.seen_unread') ?></option>
        <option value="1"<?= $seen === '1' ? ' selected' : '' ?>><?= te('mail.inbox.seen_read') ?></option>
      </select>
    </label>
    <label><?= te('mail.sends.filter_q') ?>
      <input name="q" value="<?= e($q) ?>" placeholder="<?= te('mail.inbox.filter_q_ph') ?>" data-filter-debounce>
    </label>
  </form>
</section>

<?php if ($items === []): ?>
  <p class="muted"><?= te('mail.inbox.empty') ?></p>
<?php else: ?>
<table class="data-table">
  <thead>
    <tr>
      <th><?= te('mail.sends.col.id') ?></th>
      <th><?= te('mail.inbox.col.from') ?></th>
      <th><?= te('mail.sends.col.subject') ?></th>
      <th><?= te('mail.inbox.col.received') ?></th>
      <th><?= te('mail.inbox.col.seen') ?></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($items as $row): ?>
    <tr<?= empty($row['seen']) ? ' class="is-unread"' : '' ?>>
      <td><a href="/mail/inbox/<?= (int)$row['id'] ?>"><?= (int)$row['id'] ?></a></td>
      <td><?= e((string)($row['from_name'] !== '' ? $row['from_name'] . ' <' . $row['from'] . '>' : $row['from'])) ?></td>
      <td><?= e((string)$row['subject']) ?></td>
      <td><?= (int)$row['received_at'] > 0 ? e(date('Y-m-d H:i', (int)$row['received_at'])) : '—' ?></td>
      <td><?= !empty($row['seen']) ? te('mail.inbox.seen_yes') : te('mail.inbox.seen_no') ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<p class="muted"><?= te('mail.inbox.total', ['n' => (string)(int)$total]) ?></p>
<?php endif; ?>
