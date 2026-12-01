<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $q */
/** @var string $status */
/** @var list<array<string,mixed>> $pending */
/** @var bool $canManage */
/** @var string $flashOk */
/** @var string $flashErr */
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <h1><?= te('ai_employees.menu.list') ?></h1>
      <p class="muted"><?= te('ai_employees.list.lead') ?></p>
    </div>
    <?php if ($canManage): ?>
    <div class="page-actions">
      <a class="btn-primary" href="/ai-employees/new"><?= te('ai_employees.list.add') ?></a>
    </div>
    <?php endif; ?>
  </div>
</section>

<?php if ($flashOk !== ''): ?><div class="flash flash-ok"><?= e($flashOk) ?></div><?php endif; ?>
<?php if ($flashErr !== ''): ?><div class="flash flash-warn"><?= e($flashErr) ?></div><?php endif; ?>

<section class="ai-emp-inbox" id="approvals-inbox">
  <h2><?= te('ai_employees.inbox.title') ?> <span class="muted">(<?= count($pending) ?>)</span></h2>
  <?php if ($pending === []): ?>
    <p class="muted"><?= te('ai_employees.inbox.empty') ?></p>
  <?php else: ?>
  <div class="table-wrap">
    <table class="data">
      <thead>
        <tr>
          <th><?= te('ai_employees.inbox.col.employee') ?></th>
          <th><?= te('ai_employees.inbox.col.category') ?></th>
          <th><?= te('ai_employees.inbox.col.request') ?></th>
          <th><?= te('ai_employees.inbox.col.decide') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($pending as $a): ?>
        <tr>
          <td><a href="/ai-employees/<?= (int)$a['EMPLOYEE_ID'] ?>#approvals"><?= e((string)($a['employee_name'] ?? '')) ?></a></td>
          <td><?= e((string)$a['CATEGORY']) ?></td>
          <td>
            <strong><?= e((string)$a['TITLE']) ?></strong>
            <?php if ((string)($a['SUMMARY_MD'] ?? '') !== ''): ?><div class="muted"><?= e(mb_substr((string)$a['SUMMARY_MD'], 0, 300)) ?></div><?php endif; ?>
          </td>
          <td>
            <?php if ($canManage): ?>
            <form method="post" action="/ai-employees" class="inline-form">
              <input type="hidden" name="action" value="approval_decide">
              <input type="hidden" name="approval_id" value="<?= (int)$a['ID'] ?>">
              <input type="text" name="note" maxlength="500" placeholder="<?= te('ai_employees.inbox.note') ?>">
              <button class="btn-primary" name="decision" value="approve" type="submit"><?= te('ai_employees.inbox.approve') ?></button>
              <button class="btn-secondary" name="decision" value="reject" type="submit"><?= te('ai_employees.inbox.reject') ?></button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<form class="filters" method="get" action="/ai-employees" data-auto-filter>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('ai_employees.list.search') ?>" data-filter-debounce>
  <select name="status" data-filter-debounce>
    <option value=""><?= te('ai_employees.list.status_all') ?></option>
    <?php foreach (['active', 'paused', 'disabled', 'archived'] as $s): ?>
      <option value="<?= e($s) ?>"<?= $status === $s ? ' selected' : '' ?>><?= te('ai_employees.status.' . $s) ?></option>
    <?php endforeach; ?>
  </select>
</form>

<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('ai_employees.col.name') ?></th>
        <th><?= te('ai_employees.col.role') ?></th>
        <th><?= te('ai_employees.col.status') ?></th>
        <th><?= te('ai_employees.col.runtime') ?></th>
        <th><?= te('ai_employees.col.last_seen') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $it): ?>
      <tr>
        <td><a href="/ai-employees/<?= (int)$it['ID'] ?>"><?= e((string)($it['user_name'] ?? '')) ?></a>
          <div class="muted"><?= e((string)$it['UID']) ?></div></td>
        <td><?= e((string)$it['ROLE_TITLE']) ?></td>
        <td><span class="badge"><?= te('ai_employees.status.' . (string)$it['STATUS']) ?></span></td>
        <td><?= e((string)$it['RUNTIME_LABEL']) ?></td>
        <td class="muted"><?= (int)$it['LAST_MCP_AT'] > 0 ? e(date('d.m.Y H:i', (int)$it['LAST_MCP_AT'])) : te('ai_employees.col.never') ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($items === []): ?>
      <tr><td colspan="5" class="muted"><?= te('ai_employees.list.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
