<?php
declare(strict_types=1);
/** @var bool $isNew */
/** @var array<string,mixed> $row */
/** @var string $message */
/** @var string $error */
/** @var bool $canEdit */
$onecId = (string)($row['onec_id'] ?? '');
$disabled = $canEdit ? '' : ' disabled';
?>
<section class="page-head">
  <h1><?= $isNew ? te('terminals.onec_map.edit.heading_new') : te('terminals.onec_map.edit.heading') ?></h1>
  <p class="muted"><?= te('terminals.onec_map.edit.hint') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide">
  <label><?= te('terminals.onec_map.col.onec_id') ?>
    <input name="onec_id" maxlength="60" required value="<?= e($onecId) ?>"<?= $disabled ?>>
  </label>
  <label><?= te('terminals.onec_map.col.client_id') ?>
    <input type="number" name="client_id" min="1" required value="<?= (int)($row['client_id'] ?? 0) ?>"<?= $disabled ?>>
  </label>
  <?php if (!$isNew): ?>
  <label><?= te('terminals.onec_map.col.client') ?>
    <input type="text" value="<?= e(trim((string)($row['client_name'] ?? '') . ' ' . (string)($row['client_tel'] ?? ''))) ?>" disabled>
  </label>
  <label><?= te('terminals.onec_map.col.source') ?>
    <input name="source" maxlength="32" value="<?= e((string)($row['source'] ?? 'manual')) ?>"<?= $disabled ?>>
  </label>
  <label><?= te('terminals.onec_map.col.first_seen') ?>
    <input type="text" value="<?= e(!empty($row['first_seen']) ? date('d.m.Y H:i', (int)$row['first_seen']) : '—') ?>" disabled>
  </label>
  <label><?= te('terminals.onec_map.col.last_seen') ?>
    <input type="text" value="<?= e(!empty($row['last_seen']) ? date('d.m.Y H:i', (int)$row['last_seen']) : '—') ?>" disabled>
  </label>
  <?php else: ?>
  <input type="hidden" name="source" value="manual">
  <?php endif; ?>
  <div class="page-actions">
    <?php if ($canEdit): ?>
    <button class="btn-primary" type="submit" name="action" value="save"><?= te('core.common.save') ?></button>
    <?php endif; ?>
    <a class="btn-secondary" href="/terminals/onec-map"><?= te('core.common.cancel') ?></a>
  </div>
</form>

<?php if (!$isNew && $canEdit): ?>
<form method="post" class="form-grid form-wide" onsubmit="return confirm(<?= tj('terminals.onec_map.confirm_delete') ?>);">
  <div class="page-actions">
    <button class="btn-danger" type="submit" name="action" value="delete"><?= te('core.common.delete') ?></button>
  </div>
</form>
<?php endif; ?>
