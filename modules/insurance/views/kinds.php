<?php
declare(strict_types=1);
$path = '/insurance/kinds';
$listId = 'insurance_kinds';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
$colSpan = 6 + BulkActions::colSpanExtra($listId);
$actionUrl = ListQuery::url($path, $filters, []);
?>
<section class="page-head">
  <?php if ($canEdit): ?>
  <div class="page-head-row"><div></div><div class="page-actions"><a class="btn-primary" href="/insurance/kinds/new"><?= te('core.common.add') ?></a></div></div>
  <?php endif; ?>
</section>
<?php if (!empty($bulkFlash)): ?><?= BulkActions::flashHtml($bulkFlash) ?><?php endif; ?>
<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('insurance.kinds.search_placeholder') ?>" data-filter-debounce>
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
        <?= ListQuery::sortTh(t('insurance.col.kind_type'), 'kind_type', $sort, $dir, $path, $filters) ?>
        <th><?= te('insurance.col.agreement') ?></th>
        <?= ListQuery::sortTh(t('insurance.col.enabled'), 'enabled', $sort, $dir, $path, $filters) ?>
      </tr>
    </thead>
    <tbody>
    <?php if ($items === []): ?><tr><td colspan="<?= (int)$colSpan ?>" class="muted"><?= te('insurance.kinds.empty') ?></td></tr><?php endif; ?>
    <?php foreach ($items as $row): ?>
      <tr<?= empty($row['enabled']) ? ' class="is-disabled"' : '' ?>>
        <?= BulkActions::td($listId, (int)$row['id']) ?>
        <td class="muted"><?php if ($canEdit): ?><a href="/insurance/kinds/<?= (int)$row['id'] ?>/edit"><?= (int)$row['id'] ?></a><?php else: ?><?= (int)$row['id'] ?><?php endif; ?></td>
        <td><?= e((string)$row['title']) ?></td>
        <td><?= e((string)($row['kind_type'] ?: '—')) ?></td>
        <td><?= e((string)($agreements[(int)$row['id_agreement']] ?? '—')) ?></td>
        <td><?= !empty($row['enabled']) ? te('core.common.on') : te('core.common.off') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?= BulkActions::endForm($listId) ?>
<?= $pager ?>
