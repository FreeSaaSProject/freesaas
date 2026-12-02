<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $q */
/** @var string $seen */
/** @var int $accountId */
/** @var int $employeeId */
/** @var list<array{id:int,label:string}> $accounts */
/** @var list<array{id:int,label:string}> $employees */
/** @var array<int,string> $accountNames */
/** @var array<int,string> $employeeNames */
/** @var bool $isManager */
$q = (string)($q ?? '');
$seen = (string)($seen ?? '');
$accountId = (int)($accountId ?? 0);
$employeeId = (int)($employeeId ?? 0);
$accounts = is_array($accounts ?? null) ? $accounts : [];
$employees = is_array($employees ?? null) ? $employees : [];
$accountNames = is_array($accountNames ?? null) ? $accountNames : [];
$employeeNames = is_array($employeeNames ?? null) ? $employeeNames : [];
$isManager = !empty($isManager);
$mailTab = 'inbox';
require __DIR__ . '/_nav.php';
?>
<section class="page-head">
  <p class="lede"><?= te('mail.inbox.lede') ?></p>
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
    <?php if ($accounts !== []): ?>
    <label><?= te('mail.filter.account') ?>
      <select name="account_id" data-auto-submit>
        <option value=""><?= te('mail.filter.account_all') ?></option>
        <?php foreach ($accounts as $opt): ?>
          <option value="<?= (int)$opt['id'] ?>"<?= $accountId === (int)$opt['id'] ? ' selected' : '' ?>><?= e((string)$opt['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php endif; ?>
    <label><?= te('mail.inbox.filter_seen') ?>
      <select name="seen" data-auto-submit>
        <option value=""><?= te('mail.inbox.seen_all') ?></option>
        <option value="0"<?= $seen === '0' ? ' selected' : '' ?>><?= te('mail.inbox.seen_unread') ?></option>
        <option value="1"<?= $seen === '1' ? ' selected' : '' ?>><?= te('mail.inbox.seen_read') ?></option>
      </select>
    </label>
    <label><?= te('mail.sends.filter_q') ?>
      <input name="q" value="<?= e($q) ?>" placeholder="<?= te('mail.inbox.filter_q_ph') ?>" data-filter-debounce>
    </label>
  </form>
</section>

<?php if ($items === []): ?>
  <p class="muted"><?= te('mail.inbox.empty') ?></p>
<?php else: ?>
<table class="data-table">
  <thead>
    <tr>
      <th><?= te('mail.sends.col.id') ?></th>
      <?php if ($isManager): ?><th><?= te('mail.filter.employee') ?></th><?php endif; ?>
      <th><?= te('mail.filter.account') ?></th>
      <th><?= te('mail.inbox.col.from') ?></th>
      <th><?= te('mail.sends.col.subject') ?></th>
      <th><?= te('mail.inbox.col.received') ?></th>
      <th><?= te('mail.inbox.col.seen') ?></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($items as $row): ?>
    <?php
      $eid = (int)($row['employee_id'] ?? 0);
      $aid = (int)($row['account_id'] ?? 0);
      $from = (string)($row['from_name'] !== '' ? $row['from_name'] . ' <' . $row['from'] . '>' : $row['from']);
    ?>
    <tr<?= empty($row['seen']) ? ' class="mail-unread"' : '' ?>>
      <td><a href="/mail/inbox/<?= (int)$row['id'] ?>"><?= (int)$row['id'] ?></a></td>
      <?php if ($isManager): ?>
        <td><?= e($eid > 0 ? (string)($employeeNames[$eid] ?? ('#' . $eid)) : '—') ?></td>
      <?php endif; ?>
      <td><?= e($aid > 0 ? (string)($accountNames[$aid] ?? ('#' . $aid)) : '—') ?></td>
      <td><?= e($from) ?></td>
      <td><a href="/mail/inbox/<?= (int)$row['id'] ?>"><?= e((string)$row['subject']) ?></a></td>
      <td><?= (int)$row['received_at'] > 0 ? e(date('Y-m-d H:i', (int)$row['received_at'])) : '—' ?></td>
      <td><?= !empty($row['seen']) ? te('mail.inbox.seen_yes') : te('mail.inbox.seen_no') ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<p class="muted"><?= te('mail.inbox.total', ['n' => (string)(int)$total]) ?></p>
<?php endif; ?>
