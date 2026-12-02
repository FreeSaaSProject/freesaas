<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $status */
/** @var string $q */
$status = (string)($status ?? '');
$q = (string)($q ?? '');
?>
<section class="page-head">
  <p class="lede"><?= te('mail.drafts.lede') ?></p>
  <form method="get" class="filters-row" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:end" data-auto-filter>
    <label><?= te('mail.drafts.filter_status') ?>
      <select name="status" data-auto-submit>
        <option value=""><?= te('mail.drafts.status_all') ?></option>
        <?php foreach (MailDraftsRepository::STATUSES as $st): ?>
          <option value="<?= e($st) ?>"<?= $status === $st ? ' selected' : '' ?>><?= te('mail.draft.status.' . $st) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('mail.sends.filter_q') ?>
      <input name="q" value="<?= e($q) ?>" placeholder="<?= te('mail.sends.filter_q_ph') ?>" data-filter-debounce>
    </label>
  </form>
</section>

<?php if ($items === []): ?>
  <p class="muted"><?= te('mail.drafts.empty') ?></p>
<?php else: ?>
<table class="data-table">
  <thead>
    <tr>
      <th><?= te('mail.sends.col.id') ?></th>
      <th><?= te('mail.sends.col.to') ?></th>
      <th><?= te('mail.sends.col.subject') ?></th>
      <th><?= te('mail.sends.col.status') ?></th>
      <th><?= te('mail.drafts.col.updated') ?></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($items as $row): ?>
    <tr>
      <td><a href="/mail/drafts/<?= (int)$row['id'] ?>"><?= (int)$row['id'] ?></a></td>
      <td><?= e((string)$row['to']) ?></td>
      <td><?= e((string)$row['subject']) ?></td>
      <td><?= te('mail.draft.status.' . (string)$row['status']) ?></td>
      <td><?= (int)$row['updated_at'] > 0 ? e(date('Y-m-d H:i', (int)$row['updated_at'])) : '—' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<p class="muted"><?= te('mail.drafts.total', ['n' => (string)(int)$total]) ?></p>
<?php endif; ?>
