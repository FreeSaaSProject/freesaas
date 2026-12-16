<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var array<int,string> $sources */
/** @var int $sourceId */
/** @var string $status */
/** @var bool $canAdmin */
/** @var bool $canDeals */
$path = '/intake';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
?>
<section class="page-head">
  <div class="page-head-row">
    <div><p class="lede"><?= t('intake.journal.lede', ['total' => (int)$total]) ?></p></div>
    <?php if ($canAdmin): ?>
    <div class="page-actions">
      <a class="btn-secondary" href="/intake/sources"><?= te('intake.menu.sources') ?></a>
    </div>
    <?php endif; ?>
  </div>
</section>

<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <select name="source_id" aria-label="<?= te('intake.col.source') ?>">
    <option value=""><?= te('intake.filter.all_sources') ?></option>
    <?php foreach ($sources as $sid => $sname): ?>
      <option value="<?= (int)$sid ?>"<?= (int)$sid === $sourceId ? ' selected' : '' ?>><?= e($sname) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="status" aria-label="<?= te('intake.col.status') ?>">
    <option value=""><?= te('intake.filter.all_statuses') ?></option>
    <?php foreach (['accepted', 'error', 'new'] as $st): ?>
      <option value="<?= e($st) ?>"<?= $st === $status ? ' selected' : '' ?>><?= te('intake.status.' . $st) ?></option>
    <?php endforeach; ?>
  </select>
</form>

<?= $pager ?>

<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= ListQuery::sortTh('ID', 'id', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('intake.col.created'), 'created_at', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('intake.col.source'), 'source_id', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('intake.col.status'), 'status', $sort, $dir, $path, $filters) ?>
        <th><?= te('intake.col.contact') ?></th>
        <th><?= te('intake.col.utm') ?></th>
        <th><?= te('intake.col.deal') ?></th>
        <th><?= te('intake.col.error') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $r):
        $utm = array_filter($r['utm'], static fn ($v): bool => $v !== '');
        $contact = array_filter($r['contact'], static fn ($v): bool => $v !== '');
    ?>
      <tr<?= $r['status'] === 'error' ? ' class="is-disabled"' : '' ?>>
        <td class="muted"><?= (int)$r['id'] ?></td>
        <td class="muted"><?= e(I18n::formatDate((int)$r['created_at'], 'datetime')) ?></td>
        <td><?= e((string)($r['source_name'] !== '' ? $r['source_name'] : $r['source_code'])) ?></td>
        <td><?= te('intake.status.' . (string)$r['status']) ?></td>
        <td><?= e(implode(' · ', $contact)) ?></td>
        <td class="muted"><?= e(implode(' / ', $utm)) ?></td>
        <td>
          <?php if ((int)$r['deal_id'] > 0 && $canDeals): ?>
            <a href="/crm/deals/<?= (int)$r['deal_id'] ?>">#<?= (int)$r['deal_id'] ?></a>
          <?php elseif ((int)$r['deal_id'] > 0): ?>#<?= (int)$r['deal_id'] ?><?php endif; ?>
        </td>
        <td class="muted"><?= e((string)$r['error']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$items): ?>
      <tr><td colspan="8" class="muted"><?= te('intake.journal.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?= $pager ?>
