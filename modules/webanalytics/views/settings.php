<?php
declare(strict_types=1);
/** @var array<string,mixed> $cfg */
/** @var string $error */
/** @var list<array<string,mixed>> $hosts */
/** @var array<int,string> $staff */
/** @var bool $uniquesOn */
$geo = is_array($cfg['geoip'] ?? null) ? $cfg['geoip'] : [];
?>
<section class="page-head">
  <h1><?= te('webanalytics.menu.settings') ?></h1>
  <p class="lede"><?= te('webanalytics.settings.lede') ?></p>
</section>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php if ($uniquesOn): ?><div class="flash flash-warn"><?= te('webanalytics.uniques.banner') ?></div><?php endif; ?>

<div class="flash"><?= te('webanalytics.privacy.summary') ?></div>
<div class="flash"><?= te('webanalytics.privacy.uniques') ?></div>

<form method="post" class="form-grid">
  <input type="hidden" name="action" value="save">
  <label><?= te('webanalytics.settings.retention_days') ?>
    <input type="number" name="retention_days" value="<?= (int)$cfg['retention_days'] ?>" min="7" max="3650">
  </label>
  <label><?= te('webanalytics.settings.max_paths') ?>
    <input type="number" name="max_paths_per_day" value="<?= (int)$cfg['max_paths_per_day'] ?>">
  </label>
  <label><?= te('webanalytics.settings.max_referrers') ?>
    <input type="number" name="max_referrers_per_day" value="<?= (int)$cfg['max_referrers_per_day'] ?>">
  </label>
  <label><?= te('webanalytics.settings.max_utm') ?>
    <input type="number" name="max_utm_per_day" value="<?= (int)$cfg['max_utm_per_day'] ?>">
  </label>
  <label><?= te('webanalytics.settings.max_path_len') ?>
    <input type="number" name="max_path_len" value="<?= (int)$cfg['max_path_len'] ?>">
  </label>
  <label><?= te('webanalytics.settings.max_referrer_len') ?>
    <input type="number" name="max_referrer_len" value="<?= (int)$cfg['max_referrer_len'] ?>">
  </label>
  <label><?= te('webanalytics.settings.max_utm_len') ?>
    <input type="number" name="max_utm_len" value="<?= (int)$cfg['max_utm_len'] ?>">
  </label>
  <label><?= te('webanalytics.settings.rate') ?>
    <input type="number" name="rate_per_minute" value="<?= (int)$cfg['rate_per_minute'] ?>">
  </label>
  <label><?= te('webanalytics.settings.public_url') ?>
    <input name="public_url" value="<?= e((string)$cfg['public_url']) ?>">
  </label>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>

<h2><?= te('webanalytics.geoip.title') ?></h2>
<p class="muted"><?= te('webanalytics.geoip.hint') ?></p>
<?php if (!empty($geo['present'])): ?>
  <p><?= te('webanalytics.geoip.present', ['bytes' => (string)(int)$geo['bytes'], 'mtime' => date('Y-m-d H:i', (int)$geo['mtime']), 'type' => (string)($geo['type'] ?? 'country')]) ?>
    — <a href="/webanalytics/settings?download_geoip=1"><?= te('webanalytics.geoip.download') ?></a></p>
<?php else: ?>
  <p class="flash flash-warn"><?= te('webanalytics.geoip.missing') ?></p>
<?php endif; ?>
<form method="post" enctype="multipart/form-data" class="form-grid">
  <input type="hidden" name="action" value="upload_geoip">
  <label><?= te('webanalytics.geoip.upload') ?>
    <input type="file" name="geoip" accept=".mmdb,application/octet-stream">
  </label>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('webanalytics.geoip.upload_btn') ?></button>
  </div>
</form>

<h2><?= te('webanalytics.acl.title') ?></h2>
<p class="muted"><?= te('webanalytics.acl.hint') ?></p>
<form method="post" class="form-grid">
  <input type="hidden" name="action" value="save_acl">
  <label><?= te('webanalytics.acl.user') ?>
    <select name="user_id">
      <?php foreach ($staff as $id => $name): ?>
        <option value="<?= (int)$id ?>"><?= e($name) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php foreach ($hosts as $h): ?>
    <label class="check">
      <input type="checkbox" name="host_ids[]" value="<?= (int)$h['id'] ?>">
      <?= e((string)$h['host']) ?>
    </label>
  <?php endforeach; ?>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>
