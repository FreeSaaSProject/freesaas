<?php
declare(strict_types=1);
?>
<section class="page-head">
  <h1><?= $isNew ? te('insurance.edit.agreement_new') : e((string)($row['title'] ?? '')) ?></h1>
</section>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<form method="post" class="form-grid form-wide">
  <label><?= te('insurance.col.title') ?> <input name="title" maxlength="255" value="<?= e((string)($row['title'] ?? '')) ?>" required></label>
  <label><?= te('insurance.col.number') ?> <input name="number" maxlength="64" value="<?= e((string)($row['number'] ?? '')) ?>"></label>
  <label><?= te('insurance.col.date_from') ?> <input name="date_from" type="date" value="<?= e((string)($row['date_from'] ?? '')) ?>"></label>
  <label><?= te('insurance.col.date_to') ?> <input name="date_to" type="date" value="<?= e((string)($row['date_to'] ?? '')) ?>"></label>
  <label class="check"><input type="checkbox" name="enabled" value="1"<?= !isset($row['enabled']) || !empty($row['enabled']) ? ' checked' : '' ?>> <?= te('insurance.col.enabled') ?></label>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/insurance/agreements"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<?php if (!$isNew): ?><?= EntityDelete::form('insurance_agreements', (int)($row['id'] ?? 0)) ?><?php endif; ?>
