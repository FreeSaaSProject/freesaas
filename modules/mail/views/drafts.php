<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $status */
/** @var string $q */
/** @var int $employeeId */
/** @var list<array{id:int,label:string}> $employees */
/** @var array<int,string> $employeeNames */
/** @var bool $isManager */
$status = (string)($status ?? '');
$q = (string)($q ?? '');
$employeeId = (int)($employeeId ?? 0);
$employees = is_array($employees ?? null) ? $employees : [];
$employeeNames = is_array($employeeNames ?? null) ? $employeeNames : [];
$isManager = !empty($isManager);
$mailTab = 'drafts';
require __DIR__ . '/_nav.php';
?>
<section class="page-head">
  <p class="lede"><?= te('mail.drafts.lede') ?></p>
  <form method="get" class="mail-filters" data-auto-filter>
    <?php if ($isManager && $employees !== []): ?>
    <label><?= te('mail.filter.employee') ?>
      <select name="employee_id" data-auto-submit>
        <option value=""><?= te('mail.filter.employee_all') ?></option>
        <?php foreach ($employees as $opt): ?>
          <option value="<?= (int)$opt['id'] ?>"<?= $employeeId === (int)$opt['id'] ? ' selected' : '' ?>><?= e((string)$opt['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php endif; ?>
    <label><?= te('mail.drafts.filter_status') ?>
      <select name="status" data-auto-submit>
        <option value=""><?= te('mail.drafts.status_all') ?></option>
        <?php foreach (MailDraftsRepository::STATUSES as $st): ?>
          <option value="<?= e($st) ?>"<?= $status === $st ? ' selected' : '' ?>><?= te('mail.draft.status.' . $st) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('mail.sends.filter_q') ?>
      <input name="q" value="<?= e($q) ?>" placeholder="<?= te('mail.sends.filter_q_ph') ?>" data-filter-debounce>
    </label>
  </form>
</section>

<?php if ($items === []): ?>
  <p class="muted"><?= te('mail.drafts.empty') ?></p>
<?php else: ?>
<table class="data-table">
  <thead>
    <tr>
      <th><?= te('mail.sends.col.id') ?></th>
      <?php if ($isManager): ?><th><?= te('mail.filter.employee') ?></th><?php endif; ?>
      <th><?= te('mail.sends.col.to') ?></th>
      <th><?= te('mail.sends.col.subject') ?></th>
      <th><?= te('mail.sends.col.status') ?></th>
      <th><?= te('mail.drafts.col.updated') ?></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($items as $row): ?>
    <?php
      $st = (string)($row['status'] ?? 'draft');
      $statusClass = match ($st) {
          'pending_approval' => 'is-pending',
          'sent', 'approved' => 'is-sent',
          'rejected' => 'is-rejected',
          default => 'is-draft',
      };
      $eid = (int)($row['employee_id'] ?? 0);
    ?>
    <tr>
      <td><a href="/mail/drafts/<?= (int)$row['id'] ?>"><?= (int)$row['id'] ?></a></td>
      <?php if ($isManager): ?>
        <td><?= e($eid > 0 ? (string)($employeeNames[$eid] ?? ('#' . $eid)) : '—') ?></td>
      <?php endif; ?>
      <td><?= e((string)$row['to']) ?></td>
      <td><a href="/mail/drafts/<?= (int)$row['id'] ?>"><?= e((string)$row['subject']) ?></a></td>
      <td><span class="mail-status <?= e($statusClass) ?>"><?= te('mail.draft.status.' . $st) ?></span></td>
      <td><?= (int)$row['updated_at'] > 0 ? e(date('Y-m-d H:i', (int)$row['updated_at'])) : '—' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<p class="muted"><?= te('mail.drafts.total', ['n' => (string)(int)$total]) ?></p>
<?php endif; ?>
