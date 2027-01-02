<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $q */
/** @var int $kindId */
/** @var string $invalid */
/** @var array<int,string> $kindOptions */
/** @var bool $canEdit */
$path = '/insurance';
$listId = 'insurance';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
$colSpan = 7 + BulkActions::colSpanExtra($listId);
$actionUrl = ListQuery::url($path, $filters, []);
?>
<section class="page-head">
  <?php if ($canEdit): ?>
  <div class="page-head-row">
    <div></div>
    <div class="page-actions">
      <a class="btn-primary" href="/insurance/new"><?= te('core.common.add') ?></a>
    </div>
  </div>
  <?php endif; ?>
</section>
<?php if (!empty($bulkFlash)): ?><?= BulkActions::flashHtml($bulkFlash) ?><?php endif; ?>
<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('insurance.list.search_placeholder') ?>" data-filter-debounce>
  <select name="kind_id" data-auto-submit>
    <option value=""><?= te('core.common.all') ?></option>
    <?php foreach ($kindOptions as $id => $title): ?>
      <option value="<?= (int)$id ?>"<?= $kindId === (int)$id ? ' selected' : '' ?>><?= e($title) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="invalid" data-auto-submit>
    <option value=""><?= te('core.common.all') ?></option>
    <option value="0"<?= $invalid === '0' ? ' selected' : '' ?>><?= te('insurance.list.valid') ?></option>
    <option value="1"<?= $invalid === '1' ? ' selected' : '' ?>><?= te('insurance.list.invalid') ?></option>
  </select>
</form>
<?= $pager ?>
<?= BulkActions::beginForm($listId, $actionUrl) ?>
<?= BulkActions::bar($listId) ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= BulkActions::th($listId) ?>
        <?= ListQuery::sortTh('ID', 'id', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('insurance.col.series'), 'id', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('insurance.col.number'), 'number', $sort, $dir, $path, $filters) ?>
        <th><?= te('insurance.col.kind') ?></th>
        <?= ListQuery::sortTh(t('insurance.col.date_to'), 'date_to', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('insurance.col.invalid'), 'invalid', $sort, $dir, $path, $filters) ?>
      </tr>
    </thead>
    <tbody>
    <?php if ($items === []): ?>
      <tr><td colspan="<?= (int)$colSpan ?>" class="muted"><?= te('insurance.list.empty') ?></td></tr>
    <?php endif; ?>
    <?php foreach ($items as $row): ?>
      <tr>
        <?= BulkActions::td($listId, (int)$row['id']) ?>
        <td class="muted"><?php if ($canEdit): ?><a href="/insurance/<?= (int)$row['id'] ?>/edit"><?= (int)$row['id'] ?></a><?php else: ?><?= (int)$row['id'] ?><?php endif; ?></td>
        <td><?= e((string)($row['series'] ?: '—')) ?></td>
        <td><?= e((string)($row['number'] ?: '—')) ?></td>
        <td><?= e((string)($row['kind_title'] ?: '—')) ?></td>
        <td><?= e((string)($row['date_to'] ?: '—')) ?></td>
        <td><?= !empty($row['invalid']) ? te('insurance.list.invalid') : te('insurance.list.valid') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?= BulkActions::endForm($listId) ?>
<?= $pager ?>
