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
$path = (string)($path ?? '/mail/sends');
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
  <form method="get" class="mail-filters" data-auto-filter>
    <?= ListQuery::sortHiddenInputs((string)($filters['sort'] ?? 'id'), (string)($filters['dir'] ?? 'desc'), $perPage) ?>
    <label><?= te('mail.sends.filter_status') ?>
      <select name="status" data-auto-submit>
        <option value=""<?= $status < 0 ? ' selected' : '' ?>><?= te('mail.sends.status_all') ?></option>
        <?php foreach ([1, 2, 3, 100] as $st): ?>
          <option value="<?= $st ?>"<?= $status === $st ? ' selected' : '' ?>><?= te('mail.sends.status.' . $st) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('mail.sends.filter_q') ?>
      <input name="q" value="<?= e($q) ?>" placeholder="<?= te('mail.sends.filter_q_ph') ?>" data-filter-debounce>
    </label>
  </form>
</section>

<?= $pager ?>

<?php if ($items === []): ?>
  <p class="muted"><?= te('mail.sends.empty') ?></p>
<?php else: ?>
<table class="data-table">
  <thead>
    <tr>
      <th><?= te('mail.sends.col.id') ?></th>
      <th><?= te('mail.sends.col.to') ?></th>
      <th><?= te('mail.sends.col.subject') ?></th>
      <th><?= te('mail.sends.col.operator') ?></th>
      <th><?= te('mail.sends.col.status') ?></th>
      <th><?= te('mail.sends.col.dtsend') ?></th>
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
      if (mb_strlen($subject) > 100) {
          $subject = mb_substr($subject, 0, 100) . '…';
      }
      $toLabel = (string)($row['TO_ADDR'] ?? '');
      if ((string)($row['TO_NAME'] ?? '') !== '') {
          $toLabel = (string)$row['TO_NAME'] . ' <' . $toLabel . '>';
      }
      $opId = (int)($row['ID_OPERATOR'] ?? 0);
      $opName = $opId > 0 ? (string)($operatorNames[$opId] ?? ('#' . $opId)) : '—';
      $sid = (int)$row['ID'];
    ?>
    <tr>
      <td><a href="/mail/sends/<?= $sid ?>"><?= $sid ?></a></td>
      <td><?= e($toLabel) ?></td>
      <td><a href="/mail/sends/<?= $sid ?>"><?= e($subject) ?></a></td>
      <td><?= e($opName) ?></td>
      <td><span class="mail-status <?= e($statusClass) ?>"><?= te('mail.sends.status.' . $st) ?></span></td>
      <td><?= ((int)($row['DTSEND'] ?? 0) > 0) ? e(I18n::formatDate((int)$row['DTSEND'], 'datetime')) : '—' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?= $pager ?>
<?php endif; ?>
