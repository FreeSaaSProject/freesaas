<?php
declare(strict_types=1);
/** @var array<string,mixed>|null $row */
/** @var bool $is_new */
/** @var list<array<string,mixed>> $materials */
$row = $row ?? [];
$materials = $materials ?? [];
$idsText = implode(', ', array_map(static fn (array $m): string => (string)(int)$m['material_id'], $materials));
?>
<form method="post" class="form-grid form-wide">
  <?= Csrf::field() ?>
  <fieldset>
    <legend><?= te('social.series.sec.main') ?></legend>
    <label><?= te('social.series.field.title') ?>
      <input type="text" name="title" required maxlength="255" value="<?= e((string)($row['title'] ?? '')) ?>">
    </label>
    <label><?= te('social.series.field.description') ?>
      <textarea name="description" rows="4"><?= e((string)($row['description'] ?? '')) ?></textarea>
    </label>
    <label><?= te('social.series.field.audience') ?>
      <input type="text" name="audience" maxlength="255" value="<?= e((string)($row['audience'] ?? '')) ?>">
    </label>
    <label><?= te('social.series.field.num') ?>
      <input type="number" name="num" value="<?= (int)($row['num'] ?? 0) ?>">
    </label>
    <label class="checkbox">
      <input type="checkbox" name="enabled" value="1"<?= !isset($row['enabled']) || !empty($row['enabled']) ? ' checked' : '' ?>>
      <?= te('social.series.field.enabled') ?>
    </label>
    <label><?= te('social.series.field.material_ids') ?>
      <textarea name="material_ids" rows="3" placeholder="<?= te('social.series.field.material_ids_hint') ?>"><?= e($idsText) ?></textarea>
      <span class="field-hint muted"><?= te('social.series.field.material_ids_hint') ?></span>
    </label>
  </fieldset>
  <?php if ($materials !== []): ?>
  <fieldset>
    <legend><?= te('social.series.col.materials') ?></legend>
    <ol>
      <?php foreach ($materials as $m): ?>
        <li>
          <a href="/social/materials/<?= (int)$m['material_id'] ?>"><?= e((string)$m['title'] !== '' ? (string)$m['title'] : ('#' . (int)$m['material_id'])) ?></a>
          <span class="muted">· <?= te('social.status.' . (string)($m['status'] ?: 'idea')) ?>
            · <?= te('social.editorial.' . (string)($m['editorial_status'] ?: 'unreviewed')) ?></span>
        </li>
      <?php endforeach; ?>
    </ol>
  </fieldset>
  <?php endif; ?>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/social/series"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<?php if (empty($is_new) && !empty($row['id'])): ?>
<form method="post" class="form-danger" onsubmit="return confirm(<?= tj('social.confirm.delete') ?>);">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="delete">
  <button type="submit" class="btn-danger"><?= te('core.common.delete') ?></button>
</form>
<?php endif; ?>
