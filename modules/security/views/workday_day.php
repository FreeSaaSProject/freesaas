<?php
declare(strict_types=1);
/** @var array<string,mixed> $detail */
/** @var int $userId */
/** @var string $date */
/** @var string $prevDate */
/** @var string $nextDate */
/** @var array<int,string> $staffOptions */
/** @var int $idleGapMin */

$day = is_array($detail['day'] ?? null) ? $detail['day'] : null;
$hourly = is_array($detail['hourly'] ?? null) ? $detail['hourly'] : array_fill(0, 24, 0);
$breakdown = is_array($detail['breakdown'] ?? null) ? $detail['breakdown'] : [];
$timeline = is_array($detail['timeline'] ?? null) ? $detail['timeline'] : [];
$maxHour = max(1, max($hourly ?: [1]));
$idleGapSec = $idleGapMin * 60;
?>
<section class="page-head">
  <div class="page-head-row">
    <div class="activity-presets">
      <a class="btn-secondary" href="/security/workday/day?user_id=<?= (int)$userId ?>&date=<?= e($prevDate) ?>" data-nav-no-ret><?= te('activity.day.prev') ?></a>
      <a class="btn-secondary" href="/security/workday/day?user_id=<?= (int)$userId ?>&date=<?= e($nextDate) ?>" data-nav-no-ret><?= te('activity.day.next') ?></a>
    </div>
  </div>
</section>

<form class="filters" method="get" action="/security/workday/day" data-auto-filter>
  <select name="user_id" aria-label="<?= te('activity.summary.filter.user') ?>">
    <?php foreach ($staffOptions as $uid => $uname): ?>
      <option value="<?= (int)$uid ?>"<?= $userId === (int)$uid ? ' selected' : '' ?>><?= e($uname) ?></option>
    <?php endforeach; ?>
  </select>
  <input type="date" name="date" value="<?= e($date) ?>" aria-label="<?= te('activity.day.filter.date') ?>">
  <button type="submit" class="btn"><?= te('activity.summary.filter.apply') ?></button>
</form>

<?php if ($day === null): ?>
  <p class="muted"><?= te('activity.day.empty') ?></p>
<?php else: ?>
  <div class="activity-kpis">
    <div class="activity-kpi">
      <div class="activity-kpi-label"><?= te('activity.day.kpi.window') ?></div>
      <div class="activity-kpi-val">
        <?= $day['first_ts'] > 0 ? e(date('H:i', (int)$day['first_ts']) . ' — ' . date('H:i', (int)$day['last_ts'])) : '—' ?>
      </div>
    </div>
    <div class="activity-kpi">
      <div class="activity-kpi-label"><?= te('activity.day.kpi.active', ['gap' => $idleGapMin]) ?></div>
      <div class="activity-kpi-val"><?= e(ActivityTargets::formatMinutes((int)$day['active_min'])) ?></div>
    </div>
    <div class="activity-kpi">
      <div class="activity-kpi-label"><?= te('activity.day.kpi.entities') ?></div>
      <div class="activity-kpi-val"><?= (int)$day['entities_touched'] ?></div>
    </div>
    <div class="activity-kpi">
      <div class="activity-kpi-label"><?= te('activity.day.kpi.clients_deals') ?></div>
      <div class="activity-kpi-val"><?= (int)$day['clients_touched'] ?> / <?= (int)$day['deals_touched'] ?></div>
    </div>
    <div class="activity-kpi">
      <div class="activity-kpi-label"><?= te('activity.day.kpi.calls') ?></div>
      <div class="activity-kpi-val"><?= (int)$day['calls_cnt'] ?></div>
    </div>
    <div class="activity-kpi">
      <div class="activity-kpi-label"><?= te('activity.day.kpi.mutations') ?></div>
      <div class="activity-kpi-val"><?= (int)$day['creates_cnt'] ?> / <?= (int)$day['updates_cnt'] ?></div>
    </div>
  </div>

  <h2 class="activity-section-title"><?= te('activity.day.hourly_title') ?></h2>
  <div class="activity-hours" role="img" aria-label="<?= te('activity.day.hourly_title') ?>">
    <?php for ($h = 0; $h < 24; $h++):
      $cnt = (int)($hourly[$h] ?? 0);
      $pct = $cnt > 0 ? max(8, (int)round(($cnt / $maxHour) * 100)) : 3;
    ?>
      <div class="activity-hour-col" title="<?= sprintf('%02d:00 — %d', $h, $cnt) ?>">
        <div class="activity-hour-bar<?= $cnt === 0 ? ' is-zero' : '' ?>" style="height: <?= $pct ?>%"></div>
        <div class="activity-hour-lbl"><?= sprintf('%02d', $h) ?></div>
      </div>
    <?php endfor; ?>
  </div>

  <?php if ($breakdown !== []): ?>
    <h2 class="activity-section-title"><?= te('activity.day.breakdown_title') ?></h2>
    <div class="table-wrap">
      <table class="data">
        <thead>
          <tr>
            <th><?= te('activity.day.col.module') ?></th>
            <th><?= te('activity.day.col.entity') ?></th>
            <th><?= te('activity.day.col.op') ?></th>
            <th><?= te('activity.day.col.events') ?></th>
            <th><?= te('activity.day.col.unique') ?></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($breakdown as $br): ?>
          <tr>
            <td><?= e((string)$br['module_label']) ?></td>
            <td><?= e((string)$br['entity_label']) ?></td>
            <td><span class="activity-op-pill activity-op-<?= e((string)$br['op_code']) ?>"><?= e((string)$br['op_label']) ?></span></td>
            <td><?= (int)$br['events_cnt'] ?></td>
            <td><?= (int)$br['unique_entities'] ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

  <h2 class="activity-section-title"><?= te('activity.day.timeline_title') ?></h2>
  <?php if ($timeline === []): ?>
    <p class="muted"><?= te('activity.day.timeline_ttl_note', ['days' => (int)($detail['raw_retained_days'] ?? 90)]) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table class="data">
        <thead>
          <tr>
            <th><?= te('activity.day.col.time') ?></th>
            <th><?= te('activity.day.col.gap') ?></th>
            <th><?= te('activity.day.col.op') ?></th>
            <th><?= te('activity.day.col.module') ?></th>
            <th><?= te('activity.day.col.card') ?></th>
            <th><?= te('activity.day.col.channel') ?></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($timeline as $ev):
          $gapSec = (int)$ev['gap_sec'];
          $gapMin = intdiv($gapSec, 60);
          $eid = (int)$ev['entity_id'];
          $url = $ev['url'] ?? null;
          $cnt = (int)$ev['cnt'];
        ?>
          <tr>
            <td><code><?= e((string)$ev['time']) ?></code></td>
            <td class="<?= $gapSec > $idleGapSec ? 'activity-gap-long' : 'muted' ?>">
              <?= $gapMin > 0 ? e('+' . ActivityTargets::formatMinutes($gapMin)) : '' ?>
            </td>
            <td>
              <span class="activity-op-pill activity-op-<?= e((string)$ev['op_code']) ?>"><?= e((string)$ev['op_label']) ?></span>
              <?php if ($cnt > 1): ?>
                <span class="muted"><?= te('activity.day.bulk_cnt', ['n' => $cnt]) ?></span>
              <?php endif; ?>
            </td>
            <td class="muted"><?= e((string)$ev['module_label']) ?></td>
            <td>
              <?php if ($eid > 0 && is_string($url) && $url !== ''): ?>
                <a href="<?= e($url) ?>"><?= e((string)$ev['entity_label']) ?> #<?= $eid ?></a>
              <?php elseif ($eid > 0): ?>
                <?= e((string)$ev['entity_label']) ?> #<?= $eid ?>
              <?php else: ?>
                <span class="muted"><?= e((string)$ev['entity_label']) ?></span>
              <?php endif; ?>
            </td>
            <td class="muted"><?= e((string)$ev['channel_label']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
<?php endif; ?>
