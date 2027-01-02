<?php
declare(strict_types=1);
$path = '/insurance/visits';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
?>
<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('insurance.visits.search_placeholder') ?>" data-filter-debounce>
  <select name="not_by_policy" data-auto-submit>
    <option value=""><?= te('core.common.all') ?></option>
    <option value="1"<?= $gap === '1' ? ' selected' : '' ?>><?= te('insurance.visits.filter_gap') ?></option>
  </select>
</form>
<?= $pager ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= ListQuery::sortTh('ID', 'id', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('insurance.col.dt'), 'dt', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('insurance.col.summ'), 'summ', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('insurance.col.pay_company'), 'pay_company', $sort, $dir, $path, $filters) ?>
        <th><?= te('insurance.col.counterparty') ?></th>
        <th><?= te('insurance.col.not_by_policy') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php if ($items === []): ?><tr><td colspan="6" class="muted"><?= te('insurance.visits.empty') ?></td></tr><?php endif; ?>
    <?php foreach ($items as $row): ?>
      <?php $key = (string)($row['counterparty_key'] ?? ''); ?>
      <tr>
        <td class="muted"><?= (int)$row['id'] ?></td>
        <td><?= e(date('Y-m-d H:i', (int)$row['dt'])) ?></td>
        <td><?= e(number_format((float)$row['summ'], 2, '.', ' ')) ?></td>
        <td><?= e(number_format((float)$row['pay_company'], 2, '.', ' ')) ?></td>
        <td><?= $key !== '' ? e(t('insurance.counterparty.short', ['key' => substr($key, 0, 8)])) : '—' ?></td>
        <td><?= !empty($row['not_by_policy']) ? te('core.common.yes') : te('core.common.no') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?= $pager ?>
