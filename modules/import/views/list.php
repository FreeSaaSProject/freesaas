<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $source */
/** @var string $status */
/** @var string $q */
/** @var int $page */
/** @var int $limit */
?>
<p class="lede"><?= te('import.list.lede') ?></p>

<div class="page-actions">
  <?php if (Auth::can('import.manage')): ?>
    <a class="btn" href="/import/tabular"><?= te('import.list.action.tabular') ?></a>
  <?php endif; ?>
</div>

<form method="get" class="form-inline" style="margin:1rem 0">
  <label><?= te('import.list.filter.source') ?>
    <input type="text" name="source" value="<?= e($source) ?>">
  </label>
  <label><?= te('import.list.filter.status') ?>
    <select name="status">
      <option value="">—</option>
      <?php foreach (['dry_run', 'applied', 'rolled_back', 'failed'] as $st): ?>
        <option value="<?= e($st) ?>"<?= $status === $st ? ' selected' : '' ?>><?= te('import.status.' . $st) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>q
    <input type="text" name="q" value="<?= e($q) ?>">
  </label>
  <button type="submit" class="btn-secondary"><?= te('import.list.filter.apply') ?></button>
</form>

<?php if ($items === []): ?>
  <p class="muted"><?= te('import.list.empty') ?></p>
<?php else: ?>
<table class="data-table">
  <thead>
    <tr>
      <th><?= te('import.list.col.id') ?></th>
      <th><?= te('import.list.col.source') ?></th>
      <th><?= te('import.list.col.external') ?></th>
      <th><?= te('import.list.col.status') ?></th>
      <th><?= te('import.list.col.counts') ?></th>
      <th><?= te('import.list.col.when') ?></th>
    </tr>
  </thead>
  <tbody>
    <?php foreach ($items as $row): ?>
      <?php
        $id = (int)$row['ID'];
        $stKey = 'import.status.' . (string)$row['STATUS'];
        $stLabel = t($stKey);
        if ($stLabel === $stKey) {
            $stLabel = (string)$row['STATUS'];
        }
      ?>
      <tr>
        <td><a href="/import/batches/<?= $id ?>"><?= $id ?></a></td>
        <td><?= e((string)$row['SOURCE']) ?></td>
        <td><?= e((string)$row['EXTERNAL_BATCH_ID']) ?></td>
        <td><?= e($stLabel) ?></td>
        <td><?= (int)$row['CREATED'] ?> / <?= (int)$row['UPDATED'] ?> / <?= (int)$row['ERRORS'] ?></td>
        <td><?= e(date('Y-m-d H:i', (int)$row['DT_CREATE'])) ?></td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>
<p class="muted"><?= e((string)$total) ?></p>
<?php endif; ?>
