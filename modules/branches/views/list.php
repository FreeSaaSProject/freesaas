<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $q */
/** @var string $enabled */
/** @var array<string,string> $priceLabels */
/** @var bool $canEdit */
/** @var string $sort */
/** @var string $dir */
/** @var int $page */
/** @var int $perPage */
/** @var bool $showAll */
/** @var array<string,mixed> $filters */
/** @var array<string,mixed>|null $bulkFlash */
$path = '/branches';
$listId = 'branches';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
$colSpan = 8 + BulkActions::colSpanExtra($listId);
$actionUrl = ListQuery::url($path, $filters, []);
?>
<section class="page-head">
  <?php if ($canEdit): ?>
  <div class="page-head-row">
    <div></div>
    <div class="page-actions">
      <a class="btn-secondary" href="/branches/readiness"><?= te('branches.menu.readiness') ?></a>
      <a class="btn-primary" href="/branches/new"><?= te('core.common.add') ?></a>
    </div>
  </div>
  <?php endif; ?>
</section>

<?php if (!empty($bulkFlash)): ?>
  <?= BulkActions::flashHtml($bulkFlash) ?>
<?php endif; ?>

<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('branches.search_placeholder') ?>" data-filter-debounce>
  <select name="enabled">
    <option value=""<?= $enabled === '' ? ' selected' : '' ?>><?= te('branches.filter.all_states') ?></option>
    <option value="1"<?= $enabled === '1' ? ' selected' : '' ?>><?= te('branches.filter.enabled_only') ?></option>
    <option value="0"<?= $enabled === '0' ? ' selected' : '' ?>><?= te('branches.filter.disabled_only') ?></option>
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
        <?= ListQuery::sortTh(t('branches.col.name'), 'name', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('branches.col.code'), 'code', $sort, $dir, $path, $filters) ?>
        <th><?= te('branches.col.hours') ?></th>
        <th><?= te('branches.col.price_field') ?></th>
        <?= ListQuery::sortTh(t('branches.col.num'), 'num', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('branches.col.enabled'), 'enabled', $sort, $dir, $path, $filters) ?>
        <?php if ($canEdit): ?>
        <th><?= te('branches.col.catalog') ?></th>
        <?php endif; ?>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $b): ?>
      <tr>
        <?= BulkActions::td($listId, (int)$b['id']) ?>
        <td class="muted">
          <?php if ($canEdit): ?>
            <a href="/branches/<?= (int)$b['id'] ?>/edit"><?= (int)$b['id'] ?></a>
          <?php else: ?>
            <?= (int)$b['id'] ?>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($canEdit): ?>
            <a href="/branches/<?= (int)$b['id'] ?>/edit"><?= e((string)$b['name']) ?></a>
          <?php else: ?>
            <?= e((string)$b['name']) ?>
          <?php endif; ?>
          <?php if (trim((string)($b['address'] ?? '')) !== '' || trim((string)($b['tel'] ?? '')) !== ''): ?>
            <div class="muted">
              <?= e(trim((string)($b['address'] ?? '') . ((string)($b['tel'] ?? '') !== '' ? ' · ' . (string)$b['tel'] : ''), ' ·')) ?>
            </div>
          <?php endif; ?>
        </td>
        <td class="muted"><?= e((string)($b['code'] ?? '')) ?></td>
        <td>
          <?= (string)($b['hours_label'] ?? '') !== ''
              ? e((string)$b['hours_label'])
              : '<span class="muted">' . te('branches.hours.default') . '</span>' ?>
        </td>
        <td><?= e((string)($priceLabels[(string)($b['price_field'] ?? 'price')] ?? (string)($b['price_field'] ?? 'price'))) ?></td>
        <td><?= (int)($b['num'] ?? 0) ?></td>
        <td><?= !empty($b['enabled']) ? te('core.common.yes') : te('core.common.no') ?></td>
        <?php if ($canEdit): ?>
        <td>
          <a href="/branches/<?= (int)$b['id'] ?>/catalog"><?= te('branches.col.catalog') ?></a>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    <?php if (!$items): ?>
      <tr><td colspan="<?= (int)($colSpan + ($canEdit ? 1 : 0)) ?>" class="muted"><?= te('branches.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?= BulkActions::endForm($listId) ?>

<?= $pager ?>
