<?php
declare(strict_types=1);
$path = '/crm/activities';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
$todayStart = (int)mktime(0, 0, 0);
?>
<section class="page-head">
  <p class="muted"><?= te('crm.activities.lede') ?></p>
</section>
<form class="filters" method="get" action="/crm/activities" data-auto-filter>
  <?= ListQuery::sortHiddenInputs((string)$sort, (string)$dir, (int)$perPage) ?>
  <select name="status" aria-label="<?= te('crm.activities.status') ?>">
    <option value="open"<?= $status === 'open' ? ' selected' : '' ?>><?= te('crm.activities.status_open') ?></option>
    <option value="done"<?= $status === 'done' ? ' selected' : '' ?>><?= te('crm.activities.status_done') ?></option>
    <option value="all"<?= $status === 'all' ? ' selected' : '' ?>><?= te('crm.filter.all') ?></option>
  </select>
  <select name="when" aria-label="<?= te('crm.activity.due') ?>">
    <option value=""><?= te('crm.activities.when_any') ?></option>
    <option value="overdue"<?= $when === 'overdue' ? ' selected' : '' ?>><?= te('crm.desk.overdue') ?></option>
    <option value="today"<?= $when === 'today' ? ' selected' : '' ?>><?= te('crm.desk.today') ?></option>
    <option value="upcoming"<?= $when === 'upcoming' ? ' selected' : '' ?>><?= te('crm.activities.when_upcoming') ?></option>
  </select>
  <select name="kind" aria-label="<?= te('crm.activity.kind_label') ?>">
    <option value=""><?= te('crm.activities.kind_any') ?></option>
    <?php foreach (CrmActivitiesRepository::KINDS as $k): ?>
      <option value="<?= e($k) ?>"<?= $kind === $k ? ' selected' : '' ?>><?= te('crm.activity.kind.' . $k) ?></option>
    <?php endforeach; ?>
  </select>
  <?php if (!empty($showResponsibleFilter)): ?>
  <select name="responsible" aria-label="<?= te('crm.col.responsible') ?>">
    <option value=""><?= te('crm.filter.responsible_any') ?></option>
    <option value="me"<?= $responsibleRaw === 'me' ? ' selected' : '' ?>><?= te('crm.filter.responsible_me') ?></option>
    <?php foreach ($staff as $uid => $uname): ?>
      <option value="<?= (int)$uid ?>"<?= $responsibleRaw === (string)$uid ? ' selected' : '' ?>><?= e((string)$uname) ?></option>
    <?php endforeach; ?>
  </select>
  <?php else: ?>
    <input type="hidden" name="responsible" value="<?= e($responsibleRaw !== '' ? $responsibleRaw : 'me') ?>">
  <?php endif; ?>
</form>
<?= $pager ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= ListQuery::sortTh(t('crm.activity.due'), 'due_at', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('crm.activity.kind_label'), 'kind', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('crm.activity.title_field'), 'title', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('crm.menu.deals'), 'deal_title', $sort, $dir, $path, $filters) ?>
        <th><?= te('crm.col.company') ?></th>
        <th><?= te('crm.col.responsible') ?></th>
        <?php if (!empty($canEdit)): ?><th></th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
    <?php if (!$items): ?>
      <tr><td colspan="<?= !empty($canEdit) ? 7 : 6 ?>" class="muted"><?= te('crm.activity.empty') ?></td></tr>
    <?php endif; ?>
    <?php foreach ($items as $act):
        $due = (int)$act['due_at'];
        $done = (int)$act['done_at'] > 0;
        $overdue = !$done && $due > 0 && $due < $todayStart;
        $dealId = (int)$act['deal_id'];
    ?>
      <tr class="<?= $done ? 'is-done' : '' ?>">
        <td>
          <?php if ($due > 0): ?><?= e(I18n::formatDate($due, 'datetime')) ?><?php endif; ?>
          <?php if ($overdue): ?><span class="crm-act-badge is-overdue"><?= te('crm.desk.overdue') ?></span><?php endif; ?>
        </td>
        <td><span class="crm-stage-pill"><?= te('crm.activity.kind.' . (string)$act['kind']) ?></span></td>
        <td><?= e((string)$act['title']) ?></td>
        <td><a href="/crm/deals/<?= $dealId ?>"><?= e((string)($act['deal_title'] ?? ('#' . $dealId))) ?></a></td>
        <td><?php if ((int)($act['company_id'] ?? 0) > 0): ?>
          <a href="/crm/companies/<?= (int)$act['company_id'] ?>"><?= e((string)($act['company_name'] ?? '')) ?></a>
        <?php endif; ?></td>
        <td><?= e((string)($act['responsible_name'] ?? '')) ?></td>
        <?php if (!empty($canEdit)): ?>
        <td>
          <?php if (!$done): ?>
          <div class="crm-inline-actions">
            <form method="post">
              <input type="hidden" name="action" value="complete_activity">
              <input type="hidden" name="activity_id" value="<?= (int)$act['id'] ?>">
              <button class="btn-sm" type="submit"><?= te('crm.activity.complete') ?></button>
            </form>
            <form method="post">
              <input type="hidden" name="action" value="delete_activity">
              <input type="hidden" name="activity_id" value="<?= (int)$act['id'] ?>">
              <button class="btn-sm" type="submit"><?= te('core.common.delete') ?></button>
            </form>
          </div>
          <?php endif; ?>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?= $pager ?>
