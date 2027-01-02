<?php
declare(strict_types=1);
?>
<section class="page-head">
  <h1><?= $isNew ? te('insurance.edit.policy_new') : e(t('insurance.edit.policy', ['id' => (int)($row['id'] ?? 0)])) ?></h1>
</section>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<form method="post" class="form-grid form-wide">
  <label><?= te('insurance.col.kind') ?>
    <select name="id_kind">
      <option value="0">—</option>
      <?php foreach ($kinds as $id => $title): ?>
        <option value="<?= (int)$id ?>"<?= (int)($row['id_kind'] ?? 0) === (int)$id ? ' selected' : '' ?>><?= e($title) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('insurance.col.client') ?> <input name="id_client" type="number" min="0" value="<?= (int)($row['id_client'] ?? 0) ?>"></label>
  <label><?= te('insurance.col.series') ?> <input name="series" maxlength="32" value="<?= e((string)($row['series'] ?? '')) ?>"></label>
  <label><?= te('insurance.col.number') ?> <input name="number" maxlength="64" value="<?= e((string)($row['number'] ?? '')) ?>" required></label>
  <label><?= te('insurance.col.date_from') ?> <input name="date_from" type="date" value="<?= e((string)($row['date_from'] ?? '')) ?>"></label>
  <label><?= te('insurance.col.date_to') ?> <input name="date_to" type="date" value="<?= e((string)($row['date_to'] ?? '')) ?>"></label>
  <label class="check"><input type="checkbox" name="invalid" value="1"<?= !empty($row['invalid']) ? ' checked' : '' ?>> <?= te('insurance.col.invalid') ?></label>
  <label class="check"><input type="checkbox" name="enabled" value="1"<?= !isset($row['enabled']) || !empty($row['enabled']) ? ' checked' : '' ?>> <?= te('insurance.col.enabled') ?></label>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/insurance"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<?php if (!$isNew): ?><?= EntityDelete::form('insurance', (int)($row['id'] ?? 0)) ?><?php endif; ?>
