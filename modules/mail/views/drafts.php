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
/** @var string $path */
/** @var string $listId */
/** @var string $actionUrl */
/** @var array|null $bulkFlash */
$status = (string)($status ?? '');
$q = (string)($q ?? '');
$employeeId = (int)($employeeId ?? 0);
$employees = is_array($employees ?? null) ? $employees : [];
$employeeNames = is_array($employeeNames ?? null) ? $employeeNames : [];
$isManager = !empty($isManager);
$path = (string)($path ?? '/mail/drafts');
$listId = (string)($listId ?? 'mail_drafts');
$actionUrl = (string)($actionUrl ?? $path);
$mailTab = 'drafts';
require __DIR__ . '/_nav.php';
?>
<section class="page-head">
  <p class="lede"><?= te('mail.drafts.lede') ?></p>
</section>

<?php if (!empty($bulkFlash)): ?>
  <?= BulkActions::flashHtml($bulkFlash) ?>
<?php endif; ?>

<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?php if ($isManager && $employees !== []): ?>
  <select name="employee_id" data-auto-submit aria-label="<?= te('mail.filter.employee') ?>">
    <option value=""><?= te('mail.filter.employee_all') ?></option>
    <?php foreach ($employees as $opt): ?>
      <option value="<?= (int)$opt['id'] ?>"<?= $employeeId === (int)$opt['id'] ? ' selected' : '' ?>><?= e((string)$opt['label']) ?></option>
    <?php endforeach; ?>
  </select>
  <?php endif; ?>
  <select name="status" data-auto-submit aria-label="<?= te('mail.drafts.filter_status') ?>">
    <option value=""><?= te('mail.drafts.status_all') ?></option>
    <?php foreach (MailDraftsRepository::STATUSES as $st): ?>
      <option value="<?= e($st) ?>"<?= $status === $st ? ' selected' : '' ?>><?= te('mail.draft.status.' . $st) ?></option>
    <?php endforeach; ?>
  </select>
  <input type="number" name="company_id" value="<?= (int)($companyId ?? 0) > 0 ? (int)$companyId : '' ?>" min="1" placeholder="<?= te('mail.filter.company_id') ?>" data-auto-submit aria-label="<?= te('mail.filter.company_id') ?>">
  <input type="number" name="deal_id" value="<?= (int)($dealId ?? 0) > 0 ? (int)$dealId : '' ?>" min="1" placeholder="<?= te('mail.filter.deal_id') ?>" data-auto-submit aria-label="<?= te('mail.filter.deal_id') ?>">
  <input type="number" name="client_id" value="<?= (int)($clientId ?? 0) > 0 ? (int)$clientId : '' ?>" min="1" placeholder="<?= te('mail.filter.client_id') ?>" data-auto-submit aria-label="<?= te('mail.filter.client_id') ?>">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('mail.sends.filter_q_ph') ?>" data-filter-debounce>
</form>

<?php if ($items === []): ?>
  <p class="muted"><?= te('mail.drafts.empty') ?></p>
<?php else: ?>
<?= BulkActions::beginForm($listId, $actionUrl) ?>
<?= BulkActions::bar($listId) ?>
<div class="table-wrap">
<table class="data">
  <thead>
    <tr>
      <?= BulkActions::th($listId) ?>
      <th><?= te('mail.col.message') ?></th>
      <th><?= te('mail.col.when') ?></th>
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
          'discarded' => 'is-draft',
          default => 'is-draft',
      };
      $eid = (int)($row['employee_id'] ?? 0);
      $subject = (string)($row['subject'] ?? '');
      if ($subject === '') {
          $subject = t('mail.col.no_subject');
      }
      $to = (string)($row['to'] ?? '');
      $meta = [];
      if ($to !== '') {
          $meta[] = $to;
      }
      if ($isManager && $eid > 0) {
          $meta[] = (string)($employeeNames[$eid] ?? ('#' . $eid));
      }
      $trClass = $st === 'rejected' ? ' class="mail-is-error"' : '';
    ?>
    <tr<?= $trClass ?>>
      <?= BulkActions::td($listId, (int)$row['id']) ?>
      <td>
        <div class="mail-row">
          <a class="mail-row-title" href="/mail/drafts/<?= (int)$row['id'] ?>"><?= e($subject) ?></a>
          <?php if ($meta !== []): ?>
            <div class="mail-row-meta"><?= e(implode(' · ', $meta)) ?></div>
          <?php endif; ?>
          <div class="mail-row-meta">
            <span class="mail-status <?= e($statusClass) ?>"><?= te('mail.draft.status.' . $st) ?></span>
            <span class="muted">#<?= (int)$row['id'] ?></span>
          </div>
        </div>
      </td>
      <td class="muted"><?= (int)$row['updated_at'] > 0 ? e(date('Y-m-d H:i', (int)$row['updated_at'])) : '—' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?= BulkActions::endForm($listId) ?>
<p class="muted"><?= te('mail.drafts.total', ['n' => (string)(int)$total]) ?></p>
<?php endif; ?>
