<?php
declare(strict_types=1);
/** @var array<string,mixed> $report */
/** @var string $dateFrom */
/** @var string $dateTo */
/** @var int $userId */
/** @var bool $isTeam */
/** @var array<int,string> $staffOptions */
/** @var int $slaHours */
/** @var array<string,array{0:string,1:string}> $presets */
/** @var bool $hasActivity */
/** @var bool $hasAcquisition */

$ft = $report['first_touch'];
$cv = $report['conversion'];
$fmtPct = static fn($v): string => $v === null ? '—' : number_format((float)$v, 1, '.', ' ') . '%';
$fmtHours = static fn($v): string => $v === null ? '—' : number_format((float)$v, 1, '.', ' ') . ' ' . t('sales_sla.unit.hours');
$userParam = $userId > 0 && $isTeam ? '&user_id=' . $userId : '';
?>
<section class="page-head">
  <div class="page-head-row">
    <div class="sales-sla-presets">
      <?php foreach ($presets as $key => $range): ?>
        <a class="btn-secondary<?= ($dateFrom === $range[0] && $dateTo === $range[1]) ? ' is-active' : '' ?>"
           href="/sales-sla?date_from=<?= e($range[0]) ?>&date_to=<?= e($range[1]) ?><?= e($userParam) ?>" data-nav-no-ret><?= te('sales_sla.preset.' . $key) ?></a>
      <?php endforeach; ?>
    </div>
    <div class="page-actions">
      <?php if ($hasActivity): ?><a class="btn-secondary" href="/security/workday"><?= te('sales_sla.link.activity') ?></a><?php endif; ?>
      <?php if ($hasAcquisition): ?><a class="btn-secondary" href="/acquisition/calls"><?= te('sales_sla.link.acquisition') ?></a><?php endif; ?>
    </div>
  </div>
  <p class="lede"><?= $isTeam ? t('sales_sla.lede.team') : t('sales_sla.lede.own') ?></p>
</section>

<form class="filters" method="get" action="/sales-sla" data-auto-filter>
  <input type="date" name="date_from" value="<?= e($dateFrom) ?>" aria-label="<?= te('sales_sla.filter.date_from') ?>">
  <input type="date" name="date_to" value="<?= e($dateTo) ?>" aria-label="<?= te('sales_sla.filter.date_to') ?>">
  <?php if ($isTeam): ?>
  <select name="user_id" aria-label="<?= te('sales_sla.filter.user') ?>">
    <option value="0"><?= te('sales_sla.filter.all_users') ?></option>
    <?php foreach ($staffOptions as $uid => $uname): ?>
      <option value="<?= (int)$uid ?>"<?= $userId === (int)$uid ? ' selected' : '' ?>><?= e($uname) ?></option>
    <?php endforeach; ?>
  </select>
  <?php endif; ?>
  <button type="submit" class="btn"><?= te('sales_sla.filter.apply') ?></button>
</form>

<div class="sales-sla-kpis">
  <div class="sales-sla-kpi">
    <div class="sales-sla-kpi-label"><?= te('sales_sla.kpi.new_deals') ?></div>
    <div class="sales-sla-kpi-val"><?= (int)$report['new_deals'] ?></div>
  </div>
  <div class="sales-sla-kpi">
    <div class="sales-sla-kpi-label"><?= te('sales_sla.kpi.within_sla', ['hours' => $slaHours]) ?></div>
    <div class="sales-sla-kpi-val"><?= e($fmtPct($ft['within_pct'])) ?></div>
    <div class="muted"><?= (int)$ft['within_sla'] ?> / <?= (int)$ft['measured'] ?></div>
  </div>
  <div class="sales-sla-kpi">
    <div class="sales-sla-kpi-label"><?= te('sales_sla.kpi.avg_touch') ?></div>
    <div class="sales-sla-kpi-val"><?= e($fmtHours($ft['avg_hours'])) ?></div>
    <div class="muted"><?= te('sales_sla.kpi.median') ?>: <?= e($fmtHours($ft['median_hours'])) ?></div>
  </div>
  <div class="sales-sla-kpi">
    <div class="sales-sla-kpi-label"><?= te('sales_sla.kpi.untouched') ?></div>
    <div class="sales-sla-kpi-val"><?= (int)$ft['untouched'] ?></div>
    <div class="muted"><?= te('sales_sla.kpi.breached_open') ?>: <?= (int)$ft['breached_open'] ?></div>
  </div>
  <div class="sales-sla-kpi">
    <div class="sales-sla-kpi-label"><?= te('sales_sla.kpi.overdue') ?></div>
    <div class="sales-sla-kpi-val"><?= $report['overdue'] === null ? '—' : (int)$report['overdue'] ?></div>
    <div class="muted"><?= $report['overdue'] === null ? te('sales_sla.kpi.overdue_na') : te('sales_sla.kpi.overdue_now') ?></div>
  </div>
  <div class="sales-sla-kpi">
    <div class="sales-sla-kpi-label"><?= te('sales_sla.kpi.win_rate') ?></div>
    <div class="sales-sla-kpi-val"><?= e($fmtPct($cv['win_rate_closed'])) ?></div>
    <div class="muted"><?= te('sales_sla.kpi.win_rate_all') ?>: <?= e($fmtPct($cv['win_rate_all'])) ?></div>
  </div>
</div>
<?php if (!empty($ft['truncated'])): ?>
  <p class="muted"><?= te('sales_sla.note.truncated', ['n' => \SalesSlaRepository::FIRST_TOUCH_LIMIT]) ?></p>
<?php endif; ?>

<h2><?= te('sales_sla.conversion.title') ?></h2>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('sales_sla.col.pipeline') ?></th>
        <th><?= te('sales_sla.col.total') ?></th>
        <th><?= te('sales_sla.col.won') ?> (S)</th>
        <th><?= te('sales_sla.col.lost') ?> (F)</th>
        <th><?= te('sales_sla.col.open') ?> (P)</th>
        <th><?= te('sales_sla.col.win_rate') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($report['by_pipeline'] as $p): ?>
      <tr>
        <td><?= e((string)$p['name']) ?></td>
        <td><?= (int)$p['total'] ?></td>
        <td><?= (int)$p['won'] ?></td>
        <td><?= (int)$p['lost'] ?></td>
        <td><?= (int)$p['open'] ?></td>
        <td><?= e($fmtPct($p['win_rate_closed'])) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($report['by_pipeline'] === []): ?>
      <tr><td colspan="6" class="muted"><?= te('sales_sla.empty') ?></td></tr>
    <?php else: ?>
      <tr>
        <td><strong><?= te('sales_sla.col.all') ?></strong></td>
        <td><strong><?= (int)$cv['won'] + (int)$cv['lost'] + (int)$cv['open'] ?></strong></td>
        <td><strong><?= (int)$cv['won'] ?></strong></td>
        <td><strong><?= (int)$cv['lost'] ?></strong></td>
        <td><strong><?= (int)$cv['open'] ?></strong></td>
        <td><strong><?= e($fmtPct($cv['win_rate_closed'])) ?></strong></td>
      </tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>

<h2><?= te('sales_sla.sources.title') ?></h2>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('sales_sla.col.source') ?></th>
        <th><?= te('sales_sla.col.new_deals') ?></th>
        <th><?= te('sales_sla.col.within_sla') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php
      $touchBySource = [];
      foreach ($ft['sources'] as $s) {
          $touchBySource[(string)$s['source']] = $s;
      }
    ?>
    <?php foreach ($report['by_source'] as $s): ?>
      <?php $ts = $touchBySource[(string)$s['source']] ?? null; ?>
      <tr>
        <td><?= (string)$s['source'] !== '' ? e((string)$s['source']) : '<span class="muted">' . te('sales_sla.source.none') . '</span>' ?></td>
        <td><?= (int)$s['count'] ?></td>
        <td><?= $ts !== null ? (int)$ts['within_sla'] . ' / ' . (int)$ts['measured'] : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($report['by_source'] === []): ?>
      <tr><td colspan="3" class="muted"><?= te('sales_sla.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
