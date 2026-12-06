<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $q */
/** @var array<int,string> $names */
/** @var array<int,string> $accounts */
/** @var bool $canEdit */
/** @var string $sort */
/** @var string $dir */
/** @var int $page */
/** @var int $perPage */
/** @var bool $showAll */
/** @var array $filters */
/** @var array|null $bulkFlash */
/** @var string $flashOk */
$path = '/account-move-types';
$listId = 'ledger_types';
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, !empty($showAll));
$colSpan = 8 + BulkActions::colSpanExtra($listId);
$actionUrl = ListQuery::url($path, $filters, []);
?>
<section class="page-head">
  <?php if ($canEdit): ?>
  <div class="page-head-row"><div></div><div class="page-actions"><a class="btn-primary" href="/account-move-types/new"><?= te('core.common.add') ?></a></div></div>
  <?php endif; ?>
</section>
<?php if (!empty($flashOk)): ?><div class="flash flash-ok"><?= e((string)$flashOk) ?></div><?php endif; ?>
<?php if (!empty($flashWarn)): ?><div class="flash flash-warn"><?= e((string)$flashWarn) ?></div><?php endif; ?>
<?php if (!empty($bulkFlash)): ?><?= BulkActions::flashHtml($bulkFlash) ?><?php endif; ?>
<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('ledger.types.search') ?>" data-filter-debounce>
</form>
<?= $pager ?>
<?= BulkActions::beginForm($listId, $actionUrl) ?>
<?= BulkActions::bar($listId) ?>
<div class="table-wrap"><table class="data">
<thead><tr>
  <?= BulkActions::th($listId) ?>
  <?= ListQuery::sortTh(t('ledger.types.col.tree'), 'tree', $sort, $dir, $path, $filters) ?>
  <?= ListQuery::sortTh('ID', 'id', $sort, $dir, $path, $filters) ?>
  <?= ListQuery::sortTh(t('ledger.types.col.name'), 'name', $sort, $dir, $path, $filters) ?>
  <th><?= te('ledger.types.col.parent') ?></th>
  <th><?= te('ledger.types.col.direction') ?></th>
  <th><?= te('ledger.types.col.moves') ?></th>
  <?= ListQuery::sortTh(t('ledger.types.col.enabled'), 'enabled', $sort, $dir, $path, $filters) ?>
</tr></thead>
<tbody>
<?php foreach ($items as $r): ?>
<?php
  $depth = max(0, (int)($r['depth'] ?? 0));
  $enabled = !empty($r['enabled']);
  $movesCount = (int)($r['moves_count'] ?? 0);
  $tid = (int)$r['id'];
?>
<tr>
  <?= BulkActions::td($listId, $tid) ?>
  <td class="muted"><?= $depth > 0 ? str_repeat('·', $depth) : '—' ?></td>
  <td class="muted"><?php if ($canEdit): ?><a href="/account-move-types/<?= $tid ?>/edit"><?= $tid ?></a><?php else: ?><?= $tid ?><?php endif; ?></td>
  <td style="<?= $depth > 0 ? 'padding-left:' . (0.5 + $depth * 1.0) . 'rem' : '' ?>"><?= $depth > 0 ? '<span class="muted">↳ </span>' : '' ?><?= e((string)$r['name']) ?></td>
  <td class="muted"><?= (int)$r['pid'] > 0 ? e((string)($names[(int)$r['pid']] ?? ('#' . (int)$r['pid']))) : '—' ?></td>
  <td><?= e(LedgerMovesRepository::directionLabel((int)$r['direction'])) ?></td>
  <td class="muted">
    <?php if ($movesCount > 0): ?>
      <a href="<?= e(ListQuery::url('/ledger/moves', ['type_id' => (string)$tid], [])) ?>"><?= $movesCount ?></a>
    <?php else: ?>
      0
    <?php endif; ?>
  </td>
  <td>
    <?php if ($canEdit && !($enabled && $movesCount > 0)): ?>
    <label class="switch" title="<?= $enabled ? te('ledger.types.enabled_on') : te('ledger.types.enabled_off') ?>">
      <input type="checkbox" form="type-toggle-<?= $tid ?>" name="enabled" value="1"<?= $enabled ? ' checked' : '' ?> onchange="document.getElementById('type-toggle-<?= $tid ?>').submit()">
      <span class="switch-slider" aria-hidden="true"></span>
      <span class="visually-hidden"><?= te('ledger.types.col.enabled') ?></span>
    </label>
    <?php elseif ($canEdit && $enabled && $movesCount > 0): ?>
    <label class="switch switch-locked" title="<?= te('ledger.types.err.disable_has_moves') ?>">
      <input type="checkbox" checked disabled>
      <span class="switch-slider" aria-hidden="true"></span>
      <span class="visually-hidden"><?= te('ledger.types.col.enabled') ?></span>
    </label>
    <?php else: ?>
      <span class="muted"><?= $enabled ? te('core.common.yes') : te('core.common.no') ?></span>
    <?php endif; ?>
  </td>
</tr>
<?php endforeach; ?>
<?php if (!$items): ?><tr><td colspan="<?= (int)$colSpan ?>" class="muted"><?= te('ledger.types.empty') ?></td></tr><?php endif; ?>
</tbody></table></div>
<?= BulkActions::endForm($listId) ?>
<?php if ($canEdit): ?>
  <?php foreach ($items as $r): ?>
  <form id="type-toggle-<?= (int)$r['id'] ?>" method="post" action="<?= e($actionUrl) ?>" class="visually-hidden" aria-hidden="true">
    <input type="hidden" name="action" value="toggle_enabled">
    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
  <?php endforeach; ?>
<?php endif; ?>
<?= $pager ?>
