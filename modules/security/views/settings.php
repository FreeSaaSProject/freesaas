<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var array<string,int> $values */
/** @var list<array{table:string,exists:bool,rows:int,size_bytes:int,size_mb:float}> $storage */
?>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" action="/security/settings" class="form-grid">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="_from_html_form" value="1">
  <fieldset>
    <legend><?= te('activity.settings.title') ?></legend>
    <label><?= te('security.settings.retention_days') ?>
      <input type="number" name="retention_days" min="1" max="3650" value="<?= (int)($values['retention_days'] ?? 365) ?>">
    </label>
    <label><?= te('security.settings.agent_retention_days') ?>
      <input type="number" name="agentlog_retention_days" min="7" max="365" value="<?= (int)($values['agentlog_retention_days'] ?? 90) ?>">
    </label>
    <label><?= te('activity.settings.field.raw_ttl_days') ?>
      <input type="number" name="raw_ttl_days" min="7" max="365" value="<?= (int)($values['raw_ttl_days'] ?? 90) ?>">
    </label>
    <p class="muted"><?= te('activity.settings.field.raw_ttl_help') ?></p>

    <label><?= te('activity.settings.field.view_dedup_sec') ?>
      <input type="number" name="view_dedup_sec" min="60" max="3600" value="<?= (int)($values['view_dedup_sec'] ?? 600) ?>">
    </label>
    <p class="muted"><?= te('activity.settings.field.view_dedup_help') ?></p>

    <label><?= te('activity.settings.field.idle_gap_min') ?>
      <input type="number" name="idle_gap_min" min="5" max="60" value="<?= (int)($values['idle_gap_min'] ?? 15) ?>">
    </label>
    <p class="muted"><?= te('activity.settings.field.idle_gap_help') ?></p>

    <label class="check">
      <input type="checkbox" name="track_views" value="1"<?= !empty($values['track_views']) ? ' checked' : '' ?>>
      <?= te('activity.settings.field.track_views') ?>
    </label>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('core.common.save') ?></button>
  </div>
</form>

<h2 class="activity-section-title"><?= te('activity.settings.storage_title') ?></h2>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('activity.settings.col.table') ?></th>
        <th><?= te('activity.settings.col.rows') ?></th>
        <th><?= te('activity.settings.col.size_mb') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($storage as $st): ?>
      <tr>
        <td><code><?= e($st['table']) ?></code></td>
        <td><?= number_format((int)$st['rows'], 0, '.', ' ') ?></td>
        <td><?= e(number_format((float)$st['size_mb'], 2, '.', ' ')) ?> MB</td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<h2 class="activity-section-title"><?= te('activity.settings.maint_title') ?></h2>
<form method="post" action="/security/settings" class="form-grid">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <input type="hidden" name="action" value="rollup">
  <fieldset>
    <label><?= te('activity.settings.rollup_days') ?>
      <input type="number" name="days" min="1" max="365" value="30">
    </label>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-secondary"><?= te('activity.settings.btn_rollup') ?></button>
  </div>
</form>

<form method="post" action="/security/settings" class="form-grid">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <input type="hidden" name="action" value="prune">
  <div class="page-actions">
    <button type="submit" class="btn-secondary"><?= te('activity.settings.btn_prune') ?></button>
  </div>
</form>
