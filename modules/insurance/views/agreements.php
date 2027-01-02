<?php
declare(strict_types=1);
$path = '/insurance/agreements';
$listId = 'insurance_agreements';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
$colSpan = 6 + BulkActions::colSpanExtra($listId);
$actionUrl = ListQuery::url($path, $filters, []);
?>
<section class="page-head">
  <?php if ($canEdit): ?>
  <div class="page-head-row"><div></div><div class="page-actions"><a class="btn-primary" href="/insurance/agreements/new"><?= te('core.common.add') ?></a></div></div>
  <?php endif; ?>
</section>
<?php if (!empty($bulkFlash)): ?><?= BulkActions::flashHtml($bulkFlash) ?><?php endif; ?>
<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('insurance.agreements.search_placeholder') ?>" data-filter-debounce>
  <select name="enabled" data-auto-submit>
    <option value=""><?= te('core.common.all') ?></option>
    <option value="1"<?= $enabled === '1' ? ' selected' : '' ?>><?= te('core.common.on') ?></option>
    <option value="0"<?= $enabled === '0' ? ' selected' : '' ?>><?= te('core.common.off') ?></option>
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
        <?= ListQuery::sortTh(t('insurance.col.title'), 'title', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('insurance.col.number'), 'number', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('insurance.col.date_from'), 'date_from', $sort, $dir, $path, $filters) ?>
        <th><?= te('insurance.col.date_to') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php if ($items === []): ?><tr><td colspan="<?= (int)$colSpan ?>" class="muted"><?= te('insurance.agreements.empty') ?></td></tr><?php endif; ?>
    <?php foreach ($items as $row): ?>
      <tr<?= empty($row['enabled']) ? ' class="is-disabled"' : '' ?>>
        <?= BulkActions::td($listId, (int)$row['id']) ?>
        <td class="muted"><?php if ($canEdit): ?><a href="/insurance/agreements/<?= (int)$row['id'] ?>/edit"><?= (int)$row['id'] ?></a><?php else: ?><?= (int)$row['id'] ?><?php endif; ?></td>
        <td><?= e((string)$row['title']) ?></td>
        <td><?= e((string)($row['number'] ?: '—')) ?></td>
        <td><?= e((string)($row['date_from'] ?: '—')) ?></td>
        <td><?= e((string)($row['date_to'] ?: '—')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?= BulkActions::endForm($listId) ?>
<?= $pager ?>
