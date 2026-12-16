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
/** @var string $path */
/** @var string $listId */
/** @var string $actionUrl */
/** @var array|null $bulkFlash */
$q = (string)($q ?? '');
$seen = (string)($seen ?? '');
$accountId = (int)($accountId ?? 0);
$employeeId = (int)($employeeId ?? 0);
$accounts = is_array($accounts ?? null) ? $accounts : [];
$employees = is_array($employees ?? null) ? $employees : [];
$accountNames = is_array($accountNames ?? null) ? $accountNames : [];
$employeeNames = is_array($employeeNames ?? null) ? $employeeNames : [];
$isManager = !empty($isManager);
$path = (string)($path ?? '/mail/inbox');
$listId = (string)($listId ?? 'mail_inbox');
$actionUrl = (string)($actionUrl ?? $path);
$mailTab = 'inbox';
$canManageAccounts = !empty($canManageAccounts);
$showConnect = !empty($showConnect);
$providers = is_array($providers ?? null) ? $providers : [];
$storage = is_array($storage ?? null) ? $storage : ['label' => '—', 'free_bytes' => null];
$flashOk = (string)($flashOk ?? '');
$flashErr = (string)($flashErr ?? '');
require __DIR__ . '/_nav.php';
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <p class="lede"><?= te('mail.inbox.lede') ?></p>
      <p class="muted"><?= te('mail.storage.summary', [
          'mail' => e((string)($storage['label'] ?? '—')),
          'free' => isset($storage['free_bytes']) && $storage['free_bytes'] !== null
              ? e(MailStorage::formatBytes((int)$storage['free_bytes']))
              : '—',
      ]) ?></p>
    </div>
    <div class="page-actions">
      <?php if ($accounts !== [] || (int)($total ?? 0) > 0): ?>
      <form method="post">
        <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
        <input type="hidden" name="action" value="imap_poll">
        <button class="btn" type="submit"><?= te('mail.inbox.refresh') ?></button>
      </form>
      <?php endif; ?>
      <?php if ($canManageAccounts): ?>
        <a class="btn-primary" href="/mail/settings?tab=accounts&amp;add=1"><?= te('mail.settings.account.add') ?></a>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php if ($flashOk !== ''): ?><div class="flash flash-ok"><?= e($flashOk) ?></div><?php endif; ?>
<?php if ($flashErr !== ''): ?><div class="flash flash-warn"><?= e($flashErr) ?></div><?php endif; ?>
<?php if (!empty($bulkFlash)): ?>
  <?= BulkActions::flashHtml($bulkFlash) ?>
<?php endif; ?>

<?php if ($showConnect): ?>
<section class="mail-connect">
  <h2><?= te('mail.connect.title') ?></h2>
  <p class="muted"><?= te('mail.connect.lede') ?></p>
  <div class="mail-provider-grid" role="list">
    <?php foreach ($providers as $p): ?>
      <?php if ($canManageAccounts): ?>
        <a class="mail-provider-card mail-provider-<?= e((string)$p['id']) ?>" role="listitem" href="/mail/settings?tab=accounts&amp;add=1&amp;provider=<?= e(urlencode((string)$p['id'])) ?>">
          <span class="mail-provider-icon" aria-hidden="true"><?= e((string)$p['icon']) ?></span>
          <span class="mail-provider-label"><?= e((string)$p['label']) ?></span>
          <span class="mail-provider-hint muted"><?= e((string)$p['hint']) ?></span>
        </a>
      <?php else: ?>
        <div class="mail-provider-card mail-provider-<?= e((string)$p['id']) ?> is-static" role="listitem">
          <span class="mail-provider-icon" aria-hidden="true"><?= e((string)$p['icon']) ?></span>
          <span class="mail-provider-label"><?= e((string)$p['label']) ?></span>
          <span class="mail-provider-hint muted"><?= e((string)$p['hint']) ?></span>
        </div>
      <?php endif; ?>
    <?php endforeach; ?>
  </div>
  <?php if (!$canManageAccounts): ?>
    <p class="muted"><?= te('mail.connect.ask_admin') ?></p>
  <?php endif; ?>
</section>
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
  <?php if ($accounts !== []): ?>
  <select name="account_id" data-auto-submit aria-label="<?= te('mail.filter.account') ?>">
    <option value=""><?= te('mail.filter.account_all') ?></option>
    <?php foreach ($accounts as $opt): ?>
      <option value="<?= (int)$opt['id'] ?>"<?= $accountId === (int)$opt['id'] ? ' selected' : '' ?>><?= e((string)$opt['label']) ?></option>
    <?php endforeach; ?>
  </select>
  <?php endif; ?>
  <select name="seen" data-auto-submit aria-label="<?= te('mail.inbox.filter_seen') ?>">
    <option value=""><?= te('mail.inbox.seen_all') ?></option>
    <option value="0"<?= $seen === '0' ? ' selected' : '' ?>><?= te('mail.inbox.seen_unread') ?></option>
    <option value="1"<?= $seen === '1' ? ' selected' : '' ?>><?= te('mail.inbox.seen_read') ?></option>
  </select>
  <input type="number" name="company_id" value="<?= (int)($companyId ?? 0) > 0 ? (int)$companyId : '' ?>" min="1" placeholder="<?= te('mail.filter.company_id') ?>" data-auto-submit aria-label="<?= te('mail.filter.company_id') ?>">
  <input type="number" name="deal_id" value="<?= (int)($dealId ?? 0) > 0 ? (int)$dealId : '' ?>" min="1" placeholder="<?= te('mail.filter.deal_id') ?>" data-auto-submit aria-label="<?= te('mail.filter.deal_id') ?>">
  <input type="number" name="client_id" value="<?= (int)($clientId ?? 0) > 0 ? (int)$clientId : '' ?>" min="1" placeholder="<?= te('mail.filter.client_id') ?>" data-auto-submit aria-label="<?= te('mail.filter.client_id') ?>">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('mail.inbox.filter_q_ph') ?>" data-filter-debounce>
</form>

<?php if ($items === []): ?>
  <p class="muted"><?= te('mail.inbox.empty') ?></p>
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
      $eid = (int)($row['employee_id'] ?? 0);
      $aid = (int)($row['account_id'] ?? 0);
      $from = (string)($row['from_name'] !== '' ? $row['from_name'] . ' <' . $row['from'] . '>' : $row['from']);
      $unread = empty($row['seen']);
      $meta = [];
      if ($from !== '') {
          $meta[] = $from;
      }
      if ($aid > 0) {
          $meta[] = (string)($accountNames[$aid] ?? ('#' . $aid));
      }
      if ($isManager && $eid > 0) {
          $meta[] = (string)($employeeNames[$eid] ?? ('#' . $eid));
      }
      $trClass = $unread ? ' class="mail-unread"' : '';
    ?>
    <tr<?= $trClass ?>>
      <?= BulkActions::td($listId, (int)$row['id']) ?>
      <td>
        <div class="mail-row">
          <a class="mail-row-title" href="/mail/inbox/<?= (int)$row['id'] ?>"><?= e((string)($row['subject'] !== '' ? $row['subject'] : t('mail.col.no_subject'))) ?></a>
          <?php if ($meta !== []): ?>
            <div class="mail-row-meta"><?= e(implode(' · ', $meta)) ?></div>
          <?php endif; ?>
          <div class="mail-row-meta">
            <span class="mail-status <?= $unread ? 'is-pending' : 'is-ok' ?>"><?= $unread ? te('mail.inbox.seen_no') : te('mail.inbox.seen_yes') ?></span>
            <span class="muted">#<?= (int)$row['id'] ?></span>
          </div>
        </div>
      </td>
      <td class="muted"><?= (int)$row['received_at'] > 0 ? e(date('Y-m-d H:i', (int)$row['received_at'])) : '—' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?= BulkActions::endForm($listId) ?>
<p class="muted"><?= te('mail.inbox.total', ['n' => (string)(int)$total]) ?></p>
<?php endif; ?>
