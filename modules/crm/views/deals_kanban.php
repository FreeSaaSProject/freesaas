<?php
declare(strict_types=1);
/** @var list<array{stage:array<string,mixed>,count:int,sums:array<string,float>,items:list<array<string,mixed>>}> $columns */
/** @var list<array{stage:array<string,mixed>,count:int,sums:array<string,float>,items:list<array<string,mixed>>}> $allColumns */
$view = 'kanban';
$sort = '';
$dir = '';
$perPage = 0;
$activityBadges = is_array($activityBadges ?? null) ? $activityBadges : [];
$contactsByDeal = is_array($contactsByDeal ?? null) ? $contactsByDeal : [];
$allColumns = is_array($allColumns ?? null) ? $allColumns : $columns;
$deskInline = !empty($deskInline);
$deskActivities = !empty($deskActivities);
$canManageSettings = !empty($canManageSettings);
require __DIR__ . '/_deals_toolbar.php';
?>
<?php if (!$allColumns): ?>
  <p class="muted"><?= te('crm.kanban.no_stages') ?></p>
<?php elseif (!$columns): ?>
  <p class="muted"><?= te('crm.kanban.all_hidden') ?>
    <?php if ($canManageSettings): ?>
      <a href="/crm/settings"><?= te('crm.kanban.open_settings') ?></a>
    <?php endif; ?>
  </p>
<?php else: ?>
<div class="crm-kanban" data-crm-kanban data-can-edit="<?= $canEdit ? '1' : '0' ?>"
     data-err="<?= te('crm.kanban.move_failed') ?>">
  <?php foreach ($columns as $col): $s = $col['stage'];
      $sid = (int)$s['id'];
  ?>
  <section class="crm-kanban-col crm-sem-<?= e(strtolower((string)$s['semantic'])) ?>" data-stage-id="<?= $sid ?>">
    <header class="crm-kanban-head">
      <div class="crm-kanban-title"><?= e((string)$s['name']) ?></div>
      <div class="crm-kanban-meta">
        <span data-col-count><?= (int)$col['count'] ?></span>
        · <span data-col-sum><?= e(CrmUi::sumsLabel($col['sums'])) ?></span>
      </div>
    </header>
    <div class="crm-kanban-cards" data-drop-zone>
      <?php foreach ($col['items'] as $d):
          $did = (int)$d['id'];
          $badge = $activityBadges[$did] ?? ['open' => 0, 'overdue' => 0];
          $contact = $contactsByDeal[$did] ?? null;
      ?>
      <article class="crm-kanban-card" draggable="<?= $canEdit ? 'true' : 'false' ?>"
               data-deal-id="<?= $did ?>"
               data-amount="<?= e((string)(float)$d['amount']) ?>"
               data-currency="<?= e((string)($d['currency'] ?: 'RUB')) ?>">
        <a class="crm-kanban-card-title" href="/crm/deals/<?= $did ?>"><?= e((string)$d['title']) ?></a>
        <?php if (!empty($d['company_name'])): ?>
          <div class="muted"><?= e((string)$d['company_name']) ?></div>
        <?php endif; ?>
        <?php if ($contact): ?>
          <div class="crm-kanban-contact muted">
            <?= e((string)($contact['name'] ?? '')) ?>
            <?php if (!empty($contact['tel'])): ?> · <?= e((string)$contact['tel']) ?><?php endif; ?>
          </div>
        <?php endif; ?>
        <?php if (!empty($d['source'])): ?>
          <span class="crm-source-pill"><?= e((string)$d['source']) ?></span>
        <?php endif; ?>
        <?php if ($deskActivities && ((int)$badge['open'] > 0 || (int)$badge['overdue'] > 0)): ?>
          <div class="crm-act-badge<?= (int)$badge['overdue'] > 0 ? ' is-overdue' : '' ?>">
            <?php if ((int)$badge['overdue'] > 0): ?>
              <?= te('crm.desk.badge_overdue', ['n' => (string)(int)$badge['overdue']]) ?>
            <?php else: ?>
              <?= te('crm.desk.badge_open', ['n' => (string)(int)$badge['open']]) ?>
            <?php endif; ?>
          </div>
        <?php elseif ($deskActivities && (int)$badge['open'] < 1 && !CrmDesk::skipNoActForStage($sid)): ?>
          <div class="crm-act-badge is-empty"><?= te('crm.desk.badge_none') ?></div>
        <?php endif; ?>
        <div class="crm-kanban-card-foot">
          <span class="crm-num"><?= e(CrmUi::money((float)$d['amount'], (string)$d['currency'])) ?></span>
          <?php if (!empty($d['responsible_name'])): ?>
            <span class="muted"><?= e((string)$d['responsible_name']) ?></span>
          <?php endif; ?>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
    <?php if ($deskInline && $canEdit): ?>
    <form method="post" class="crm-inline-create" action="/crm/deals?view=kanban&amp;pipeline_id=<?= (int)$pipelineId ?>">
      <input type="hidden" name="action" value="inline_create">
      <input type="hidden" name="pipeline_id" value="<?= (int)$pipelineId ?>">
      <input type="hidden" name="stage_id" value="<?= (int)$s['id'] ?>">
      <input type="text" name="title" placeholder="<?= te('crm.desk.inline_title') ?>" required>
      <input type="text" name="contact_name" placeholder="<?= te('crm.desk.inline_name') ?>">
      <input type="tel" name="phone" placeholder="<?= te('crm.desk.inline_phone') ?>">
      <input type="number" step="0.01" name="amount" placeholder="<?= te('crm.col.amount') ?>">
      <button type="submit" class="btn-sm btn-primary"><?= te('crm.desk.inline_submit') ?></button>
    </form>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>
</div>
<?php endif; ?>
