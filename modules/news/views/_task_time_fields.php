<?php
declare(strict_types=1);
/**
 * Compact execution date + HH:MM selects (5-min) + duration + parallel.
 *
 * Expected: $deadlineTs unused; use $execDayTs / $startline / $timeSec / $allowParallel.
 * Optional: $includeDate (default true), $disabled, $showParallel (default true),
 * $dateFieldName (default TASK_EXEC_DATE), $compactLabels (ticket row style).
 */
$startline = (int)($startline ?? 0);
$timeSec = (int)($timeSec ?? 0);
$allowParallel = (int)($allowParallel ?? ($timeSec > 0 ? 0 : 1));
$includeDate = !isset($includeDate) || (bool)$includeDate;
$disabled = !empty($disabled);
$showParallel = !isset($showParallel) || (bool)$showParallel;
$dateFieldName = (string)($dateFieldName ?? 'TASK_EXEC_DATE');
$compactLabels = !empty($compactLabels);

$execDayTs = (int)($execDayTs ?? 0);
if ($execDayTs <= 0 && $startline > 0) {
    $execDayTs = $startline;
}
$dateVal = $execDayTs > 0 ? date('Y-m-d', $execDayTs) : '';
$hasStart = $startline > 0 && $timeSec > 0;
$hourSel = $hasStart ? (int)date('G', $startline) : -1;
$minSel = $hasStart ? NewsRepository::roundTaskMinute((int)date('i', $startline)) : -1;
$durMin = $timeSec > 0 ? (int)round($timeSec / 60) : 0;
$durOptions = NewsRepository::taskDurationOptions();
if ($durMin > 0 && !in_array($durMin, $durOptions, true)) {
    $durOptions[] = $durMin;
    sort($durOptions);
}
$dis = $disabled ? ' disabled' : '';
$defaultDur = NewsRepository::taskDurationDefaultMin();
$qDur = te('core.news_edit.duration_min_help');
$qPar = te('core.news_edit.allow_parallel_help');
?>
<div class="news-task-time-row form-row-inline" data-task-time-fields data-default-duration="<?= (int)$defaultDur ?>">
  <?php if ($includeDate): ?>
    <label class="<?= $compactLabels ? 'ticket-field' : 'news-task-time-date' ?>">
      <?php if ($compactLabels): ?><span class="ticket-field-label"><?= te('core.ticket.exec_date') ?></span><?php else: ?><?= te('core.ticket.exec_date') ?><?php endif; ?>
      <input type="date" name="<?= e($dateFieldName) ?>" value="<?= e($dateVal) ?>"<?= $dis ?>>
    </label>
  <?php endif; ?>
  <label class="<?= $compactLabels ? 'ticket-field' : 'news-task-time-hour' ?>">
    <?php if ($compactLabels): ?><span class="ticket-field-label"><?= te('core.news_edit.start_hour') ?></span><?php else: ?><?= te('core.news_edit.start_hour') ?><?php endif; ?>
    <select name="TASK_HOUR" data-task-time-hour<?= $dis ?>>
      <option value="">—</option>
      <?php foreach (NewsRepository::taskTimeHourOptions() as $h): ?>
        <option value="<?= $h ?>"<?= $hourSel === $h ? ' selected' : '' ?>><?= sprintf('%02d', $h) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label class="<?= $compactLabels ? 'ticket-field' : 'news-task-time-min' ?>">
    <?php if ($compactLabels): ?><span class="ticket-field-label"><?= te('core.news_edit.start_min') ?></span><?php else: ?><?= te('core.news_edit.start_min') ?><?php endif; ?>
    <select name="TASK_MINUTE" data-task-time-minute<?= $dis ?>>
      <option value="">—</option>
      <?php foreach (NewsRepository::taskTimeMinuteOptions() as $m): ?>
        <option value="<?= $m ?>"<?= $minSel === $m ? ' selected' : '' ?>><?= sprintf('%02d', $m) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label class="<?= $compactLabels ? 'ticket-field' : 'news-task-time-dur' ?>">
    <?php if ($compactLabels): ?>
      <span class="ticket-field-label"><?= te('core.news_edit.duration_min') ?>
        <abbr class="field-q" title="<?= e($qDur) ?>">?</abbr>
      </span>
    <?php else: ?>
      <?= te('core.news_edit.duration_min') ?>
      <abbr class="field-q" title="<?= e($qDur) ?>">?</abbr>
    <?php endif; ?>
    <select name="TASK_DURATION_MIN" data-task-time-duration<?= $dis ?>>
      <?php foreach ($durOptions as $d): ?>
        <option value="<?= $d ?>"<?= $durMin === $d ? ' selected' : '' ?>>
          <?= $d === 0 ? '—' : (string)$d ?>
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php if ($showParallel): ?>
    <label class="check news-task-time-parallel<?= $compactLabels ? ' ticket-field ticket-field-check' : '' ?>">
      <?php if ($compactLabels): ?>
        <span class="ticket-field-label"><?= te('core.news_edit.allow_parallel') ?>
          <abbr class="field-q" title="<?= e($qPar) ?>">?</abbr>
        </span>
      <?php endif; ?>
      <span class="news-task-time-parallel-ctrl">
        <input type="checkbox" name="ALLOW_PARALLEL" value="1"<?= $allowParallel === 1 ? ' checked' : '' ?><?= $dis ?>>
        <?php if (!$compactLabels): ?>
          <?= te('core.news_edit.allow_parallel') ?>
          <abbr class="field-q" title="<?= e($qPar) ?>">?</abbr>
        <?php endif; ?>
      </span>
    </label>
  <?php endif; ?>
</div>
