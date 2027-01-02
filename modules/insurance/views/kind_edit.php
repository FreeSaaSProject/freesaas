<?php
declare(strict_types=1);
?>
<section class="page-head">
  <h1><?= $isNew ? te('insurance.edit.kind_new') : e((string)($row['title'] ?? '')) ?></h1>
</section>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<form method="post" class="form-grid form-wide">
  <label><?= te('insurance.col.title') ?> <input name="title" maxlength="255" value="<?= e((string)($row['title'] ?? '')) ?>" required></label>
  <label><?= te('insurance.col.kind_type') ?> <input name="kind_type" maxlength="64" value="<?= e((string)($row['kind_type'] ?? '')) ?>"></label>
  <label><?= te('insurance.col.agreement') ?>
    <select name="id_agreement">
      <option value="0">—</option>
      <?php foreach ($agreements as $id => $title): ?>
        <option value="<?= (int)$id ?>"<?= (int)($row['id_agreement'] ?? 0) === (int)$id ? ' selected' : '' ?>><?= e($title) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label class="check"><input type="checkbox" name="has_limits" value="1"<?= !empty($row['has_limits']) ? ' checked' : '' ?>> <?= te('insurance.col.limits') ?></label>
  <label class="check"><input type="checkbox" name="has_letters" value="1"<?= !empty($row['has_letters']) ? ' checked' : '' ?>> <?= te('insurance.col.letters') ?></label>
  <label class="check"><input type="checkbox" name="enabled" value="1"<?= !isset($row['enabled']) || !empty($row['enabled']) ? ' checked' : '' ?>> <?= te('insurance.col.enabled') ?></label>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/insurance/kinds"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<?php if (!$isNew): ?><?= EntityDelete::form('insurance_kinds', (int)($row['id'] ?? 0)) ?><?php endif; ?>
