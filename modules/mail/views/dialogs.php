<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $q */
/** @var int $employeeId */
/** @var list<array{id:int,label:string}> $employees */
/** @var bool $isManager */
/** @var string $path */
$q = (string)($q ?? '');
$employeeId = (int)($employeeId ?? 0);
$employees = is_array($employees ?? null) ? $employees : [];
$isManager = !empty($isManager);
$path = (string)($path ?? '/mail/dialogs');
$mailTab = 'dialogs';
require __DIR__ . '/_nav.php';
?>
<section class="page-head">
  <p class="lede"><?= te('mail.dialogs.lede') ?></p>
</section>

<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?php if ($isManager && $employees !== []): ?>
  <select name="employee_id" data-auto-submit aria-label="<?= te('mail.filter.employee') ?>">
    <option value=""><?= te('mail.filter.employee_all') ?></option>
    <?php foreach ($employees as $opt): ?>
      <option value="<?= (int)$opt['id'] ?>"<?= $employeeId === (int)$opt['id'] ? ' selected' : '' ?>><?= e((string)$opt['label']) ?></option>
    <?php endforeach; ?>
  </select>
  <?php endif; ?>
  <input type="number" name="company_id" value="<?= (int)($companyId ?? 0) > 0 ? (int)$companyId : '' ?>" min="1" placeholder="<?= te('mail.filter.company_id') ?>" data-auto-submit aria-label="<?= te('mail.filter.company_id') ?>">
  <input type="number" name="deal_id" value="<?= (int)($dealId ?? 0) > 0 ? (int)$dealId : '' ?>" min="1" placeholder="<?= te('mail.filter.deal_id') ?>" data-auto-submit aria-label="<?= te('mail.filter.deal_id') ?>">
  <input type="number" name="client_id" value="<?= (int)($clientId ?? 0) > 0 ? (int)$clientId : '' ?>" min="1" placeholder="<?= te('mail.filter.client_id') ?>" data-auto-submit aria-label="<?= te('mail.filter.client_id') ?>">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('mail.dialogs.filter_q_ph') ?>" data-filter-debounce>
</form>

<?php if ($items === []): ?>
  <p class="muted"><?= te('mail.dialogs.empty') ?></p>
<?php else: ?>
<div class="table-wrap">
<table class="data">
  <thead>
    <tr>
      <th><?= te('mail.dialogs.col.peer') ?></th>
      <th><?= te('mail.col.when') ?></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($items as $row): ?>
    <?php
      $peer = (string)($row['peer'] ?? '');
      $name = trim((string)($row['name'] ?? ''));
      $title = $name !== '' ? $name : $peer;
      $unread = (int)($row['unread'] ?? 0);
      $trClass = $unread > 0 ? ' class="mail-unread"' : '';
      $lastDir = (string)($row['last_dir'] ?? '');
      $dirLabel = $lastDir === 'out' ? t('mail.dialogs.dir.out') : ($lastDir === 'in' ? t('mail.dialogs.dir.in') : '');
    ?>
    <tr<?= $trClass ?>>
      <td>
        <div class="mail-row">
          <a class="mail-row-title" href="<?= e((string)($row['open_url'] ?? MailDialogs::dialogUrl($peer))) ?>"><?= e($title) ?></a>
          <div class="mail-row-meta">
            <?php if ($name !== '' && $name !== $peer): ?>
              <span><?= e($peer) ?></span>
            <?php endif; ?>
            <span class="mail-status is-ok"><?= te('mail.dialogs.counts', [
                'in' => (string)(int)($row['inbound'] ?? 0),
                'out' => (string)(int)($row['outbound'] ?? 0),
            ]) ?></span>
            <?php if ($unread > 0): ?>
              <span class="mail-status is-pending"><?= te('mail.dialogs.unread', ['n' => (string)$unread]) ?></span>
            <?php endif; ?>
          </div>
          <?php if ((string)($row['last_subject'] ?? '') !== ''): ?>
            <div class="mail-row-meta">
              <?php if ($dirLabel !== ''): ?><span class="muted"><?= e($dirLabel) ?>:</span><?php endif; ?>
              <?= e((string)$row['last_subject']) ?>
            </div>
          <?php endif; ?>
        </div>
      </td>
      <td class="muted"><?= (int)($row['last_at'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$row['last_at'])) : '—' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<p class="muted"><?= te('mail.dialogs.total', ['n' => (string)(int)$total]) ?></p>
<?php endif; ?>
