<?php
declare(strict_types=1);
$path = '/crm/deals';
$listId = 'crm_deals';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
$colSpan = 7 + BulkActions::colSpanExtra($listId);
$actionUrl = ListQuery::url($path, $filters, []);
$view = 'list';
require __DIR__ . '/_deals_toolbar.php';
?>
<?php if (!empty($bulkFlash)): ?><?= BulkActions::flashHtml($bulkFlash) ?><?php endif; ?>
<?= $pager ?>
<?= BulkActions::beginForm($listId, $actionUrl) ?>
<?= BulkActions::bar($listId) ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= BulkActions::th($listId) ?>
        <?= ListQuery::sortTh('ID', 'id', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('crm.col.title'), 'title', $sort, $dir, $path, $filters) ?>
        <th><?= te('crm.col.company') ?></th>
        <th><?= te('crm.col.stage') ?></th>
        <?= ListQuery::sortTh(t('crm.col.amount'), 'amount', $sort, $dir, $path, $filters) ?>
        <th><?= te('crm.col.responsible') ?></th>
        <?php if (!empty($deskActivities)): ?><th><?= te('crm.desk.col_acts') ?></th><?php endif; ?>
        <?php if (!empty($deskUtm)): ?><th><?= te('crm.col.source') ?></th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
    <?php
      $activityBadges = is_array($activityBadges ?? null) ? $activityBadges : [];
      $extraCols = (!empty($deskActivities) ? 1 : 0) + (!empty($deskUtm) ? 1 : 0);
      $colSpan = 7 + $extraCols + BulkActions::colSpanExtra($listId);
    foreach ($items as $d):
      $did = (int)$d['id'];
      $badge = $activityBadges[$did] ?? ['open' => 0, 'overdue' => 0];
    ?>
      <tr>
        <?= BulkActions::td($listId, $did) ?>
        <td class="muted"><a href="/crm/deals/<?= $did ?>"><?= $did ?></a></td>
        <td><a href="/crm/deals/<?= $did ?>"><?= e((string)$d['title']) ?></a></td>
        <td><?php if ((int)$d['company_id'] > 0): ?>
          <a href="/crm/companies/<?= (int)$d['company_id'] ?>"><?= e((string)($d['company_name'] ?? '')) ?></a>
        <?php endif; ?></td>
        <td><span class="crm-stage-pill crm-sem-<?= e(strtolower((string)($d['stage_semantic'] ?? 'p'))) ?>"><?= e((string)($d['stage_name'] ?? '')) ?></span>
          <span class="muted"><?= e((string)($d['pipeline_name'] ?? '')) ?></span></td>
        <td class="crm-num"><?= e(CrmUi::money((float)$d['amount'], (string)$d['currency'])) ?></td>
        <td><?= e((string)($d['responsible_name'] ?? '')) ?></td>
        <?php if (!empty($deskActivities)): ?>
        <td><?php if ((int)$badge['overdue'] > 0): ?>
          <span class="crm-act-badge is-overdue"><?= te('crm.desk.badge_overdue', ['n' => (string)(int)$badge['overdue']]) ?></span>
        <?php elseif ((int)$badge['open'] > 0): ?>
          <span class="crm-act-badge"><?= te('crm.desk.badge_open', ['n' => (string)(int)$badge['open']]) ?></span>
        <?php elseif (!CrmDesk::skipNoActForStage((int)$d['stage_id'])): ?>
          <span class="muted"><?= te('crm.desk.badge_none') ?></span>
        <?php endif; ?></td>
        <?php endif; ?>
        <?php if (!empty($deskUtm)): ?>
        <td class="muted"><?= e((string)($d['source'] ?? '')) ?></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    <?php if (!$items): ?>
      <tr><td colspan="<?= (int)$colSpan ?>" class="muted"><?= te('crm.deals.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?= BulkActions::endForm($listId) ?>
<?= $pager ?>
