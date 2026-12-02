<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var int $status */
/** @var string $q */
/** @var int $page */
/** @var int $perPage */
/** @var bool $showAll */
/** @var array $filters */
/** @var string $path */
/** @var int $pending */
/** @var array<int,string> $operatorNames */
/** @var string $listId */
/** @var string $actionUrl */
/** @var array|null $bulkFlash */
$path = (string)($path ?? '/mail/sends');
$listId = (string)($listId ?? 'mail_sends');
$actionUrl = (string)($actionUrl ?? $path);
$showAll = !empty($showAll);
$filters = is_array($filters ?? null) ? $filters : [];
$perPage = (int)($perPage ?? 50);
$operatorNames = is_array($operatorNames ?? null) ? $operatorNames : [];
$pager = ListQuery::pager((int)$total, (int)$page, $perPage, $path, $filters, $showAll);
$mailTab = 'sends';
require __DIR__ . '/_nav.php';
?>
<section class="page-head">
  <p class="lede"><?= te('mail.sends.lede') ?> · <?= te('mail.health.queue', ['n' => (string)(int)$pending]) ?></p>
</section>

<?php if (!empty($bulkFlash)): ?>
  <?= BulkActions::flashHtml($bulkFlash) ?>
<?php endif; ?>

<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs((string)($filters['sort'] ?? 'id'), (string)($filters['dir'] ?? 'desc'), $perPage) ?>
  <select name="status" data-auto-submit aria-label="<?= te('mail.sends.filter_status') ?>">
    <option value=""<?= $status < 0 ? ' selected' : '' ?>><?= te('mail.sends.status_all') ?></option>
    <?php foreach ([1, 2, 3, 100] as $st): ?>
      <option value="<?= $st ?>"<?= $status === $st ? ' selected' : '' ?>><?= te('mail.sends.status.' . $st) ?></option>
    <?php endforeach; ?>
  </select>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('mail.sends.filter_q_ph') ?>" data-filter-debounce>
</form>

<?= $pager ?>

<?php if ($items === []): ?>
  <p class="muted"><?= te('mail.sends.empty') ?></p>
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
      $st = (int)($row['STATUS'] ?? 0);
      $statusClass = match ($st) {
          1 => 'is-pending',
          2 => 'is-sent',
          3 => 'is-error',
          default => '',
      };
      $subject = (string)($row['SUBJECT'] ?? '');
      if ($subject === '') {
          $subject = t('mail.col.no_subject');
      } elseif (mb_strlen($subject) > 120) {
          $subject = mb_substr($subject, 0, 120) . '…';
      }
      $toLabel = (string)($row['TO_ADDR'] ?? '');
      if ((string)($row['TO_NAME'] ?? '') !== '') {
          $toLabel = (string)$row['TO_NAME'] . ' <' . $toLabel . '>';
      }
      $opId = (int)($row['ID_OPERATOR'] ?? 0);
      $opName = $opId > 0 ? (string)($operatorNames[$opId] ?? ('#' . $opId)) : '';
      $sid = (int)$row['ID'];
      $err = trim((string)($row['ERROR'] ?? ''));
      $trClass = $st === 3 ? ' class="mail-is-error"' : '';
      $meta = array_values(array_filter([$toLabel, $opName !== '' ? $opName : null]));
    ?>
    <tr<?= $trClass ?>>
      <?= BulkActions::td($listId, $sid) ?>
      <td>
        <div class="mail-row">
          <a class="mail-row-title" href="/mail/sends/<?= $sid ?>"><?= e($subject) ?></a>
          <?php if ($meta !== []): ?>
            <div class="mail-row-meta"><?= e(implode(' · ', $meta)) ?></div>
          <?php endif; ?>
          <div class="mail-row-meta">
            <span class="mail-status <?= e($statusClass) ?>"><?= te('mail.sends.status.' . $st) ?></span>
            <span class="muted">#<?= $sid ?></span>
          </div>
          <?php if ($err !== ''): ?>
            <div class="mail-row-error"><?= e($err) ?></div>
          <?php endif; ?>
        </div>
      </td>
      <td class="muted"><?= ((int)($row['DTSEND'] ?? 0) > 0) ? e(I18n::formatDate((int)$row['DTSEND'], 'datetime')) : '—' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?= BulkActions::endForm($listId) ?>
<?= $pager ?>
<?php endif; ?>
