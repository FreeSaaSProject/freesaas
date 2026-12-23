<?php
declare(strict_types=1);
/** @var array<string,mixed> $summary */
/** @var string $dateFrom */
/** @var string $dateTo */
/** @var int $userId */
/** @var array<int,string> $staffOptions */
/** @var bool $canManage */
/** @var string $today */
/** @var string $yesterday */
/** @var string $weekStart */
/** @var string $monthStart */

$totals = is_array($summary['totals'] ?? null) ? $summary['totals'] : [];
$items = is_array($summary['items'] ?? null) ? $summary['items'] : [];
$isSingleDay = !empty($summary['is_single_day']);
$userParam = $userId > 0 ? '&user_id=' . (int)$userId : '';
?>
<section class="page-head">
  <div class="page-head-row">
    <div class="activity-presets">
      <a class="btn-secondary<?= ($dateFrom === $today && $dateTo === $today) ? ' is-active' : '' ?>" href="/security/workday?date_from=<?= e($today) ?>&date_to=<?= e($today) ?><?= e($userParam) ?>" data-nav-no-ret><?= te('activity.summary.preset.today') ?></a>
      <a class="btn-secondary<?= ($dateFrom === $yesterday && $dateTo === $yesterday) ? ' is-active' : '' ?>" href="/security/workday?date_from=<?= e($yesterday) ?>&date_to=<?= e($yesterday) ?><?= e($userParam) ?>" data-nav-no-ret><?= te('activity.summary.preset.yesterday') ?></a>
      <a class="btn-secondary<?= ($dateFrom === $weekStart && $dateTo === $today) ? ' is-active' : '' ?>" href="/security/workday?date_from=<?= e($weekStart) ?>&date_to=<?= e($today) ?><?= e($userParam) ?>" data-nav-no-ret><?= te('activity.summary.preset.7d') ?></a>
      <a class="btn-secondary<?= ($dateFrom === $monthStart && $dateTo === $today) ? ' is-active' : '' ?>" href="/security/workday?date_from=<?= e($monthStart) ?>&date_to=<?= e($today) ?><?= e($userParam) ?>" data-nav-no-ret><?= te('activity.summary.preset.month') ?></a>
    </div>
    <div class="page-actions">
      <?php if ($canManage): ?>
        <a class="btn" href="/security/settings"><?= te('activity.menu.settings') ?></a>
      <?php endif; ?>
    </div>
  </div>
</section>

<form class="filters" method="get" action="/security/workday" data-auto-filter>
  <input type="date" name="date_from" value="<?= e($dateFrom) ?>" title="<?= te('activity.summary.filter.date_from') ?>" aria-label="<?= te('activity.summary.filter.date_from') ?>">
  <input type="date" name="date_to" value="<?= e($dateTo) ?>" title="<?= te('activity.summary.filter.date_to') ?>" aria-label="<?= te('activity.summary.filter.date_to') ?>">
  <select name="user_id" aria-label="<?= te('activity.summary.filter.user') ?>">
    <option value="0"><?= te('activity.summary.filter.all_users') ?></option>
    <?php foreach ($staffOptions as $uid => $uname): ?>
      <option value="<?= (int)$uid ?>"<?= $userId === (int)$uid ? ' selected' : '' ?>><?= e($uname) ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="btn"><?= te('activity.summary.filter.apply') ?></button>
</form>

<div class="activity-kpis">
  <div class="activity-kpi">
    <div class="activity-kpi-label"><?= te('activity.summary.kpi.staff') ?></div>
    <div class="activity-kpi-val"><?= (int)($totals['staff_cnt'] ?? 0) ?></div>
  </div>
  <div class="activity-kpi">
    <div class="activity-kpi-label"><?= te('activity.summary.kpi.active_hours') ?></div>
    <div class="activity-kpi-val"><?= e(number_format((float)($totals['active_hours'] ?? 0), 1, '.', ' ')) ?></div>
  </div>
  <div class="activity-kpi">
    <div class="activity-kpi-label"><?= te('activity.summary.kpi.clients') ?></div>
    <div class="activity-kpi-val"><?= (int)($totals['clients_touched'] ?? 0) ?></div>
  </div>
  <div class="activity-kpi">
    <div class="activity-kpi-label"><?= te('activity.summary.kpi.calls') ?></div>
    <div class="activity-kpi-val"><?= (int)($totals['calls_cnt'] ?? 0) ?></div>
  </div>
  <div class="activity-kpi">
    <div class="activity-kpi-label"><?= te('activity.summary.kpi.writes') ?></div>
    <div class="activity-kpi-val"><?= (int)($totals['creates_cnt'] ?? 0) ?> / <?= (int)($totals['updates_cnt'] ?? 0) ?></div>
  </div>
</div>

<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('activity.summary.col.staff') ?></th>
        <?php if (!$isSingleDay): ?>
          <th><?= te('activity.summary.col.days') ?></th>
        <?php else: ?>
          <th><?= te('activity.summary.col.window') ?></th>
        <?php endif; ?>
        <th><?= te('activity.summary.col.active') ?></th>
        <th><?= te('activity.summary.col.span') ?></th>
        <th><?= te('activity.summary.col.clients') ?></th>
        <th><?= te('activity.summary.col.deals') ?></th>
        <th><?= te('activity.summary.col.calls') ?></th>
        <th><?= te('activity.summary.col.creates') ?></th>
        <th><?= te('activity.summary.col.updates') ?></th>
        <th><?= te('activity.summary.col.views') ?></th>
        <th><?= te('activity.summary.col.total') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $row):
      $uid = (int)$row['user_id'];
      $dayHref = '/security/workday/day?user_id=' . $uid . '&date=' . rawurlencode($dateTo);
    ?>
      <tr>
        <td>
          <a href="<?= e($dayHref) ?>"><strong><?= e((string)$row['user_name']) ?></strong></a>
        </td>
        <?php if (!$isSingleDay): ?>
          <td><?= (int)$row['days_cnt'] ?></td>
        <?php else: ?>
          <td class="muted">
            <?= $row['first_ts'] > 0 ? e(date('H:i', (int)$row['first_ts']) . ' — ' . date('H:i', (int)$row['last_ts'])) : '—' ?>
          </td>
        <?php endif; ?>
        <td><strong><?= e(ActivityTargets::formatMinutes((int)$row['active_min'])) ?></strong></td>
        <td class="muted"><?= e(ActivityTargets::formatMinutes((int)$row['span_min'])) ?></td>
        <td><?= (int)$row['clients_touched'] ?></td>
        <td><?= (int)$row['deals_touched'] ?></td>
        <td><?= (int)$row['calls_cnt'] ?></td>
        <td><?= (int)$row['creates_cnt'] ?></td>
        <td><?= (int)$row['updates_cnt'] ?></td>
        <td class="muted"><?= (int)$row['views_cnt'] ?></td>
        <td><?= (int)$row['total_actions'] ?></td>
        <td><a class="btn-secondary" href="<?= e($dayHref) ?>"><?= te('activity.summary.open_day') ?></a></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($items === []): ?>
      <tr><td colspan="12" class="muted"><?= te('activity.summary.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
