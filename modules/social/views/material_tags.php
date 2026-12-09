<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var bool $canEdit */
/** @var string $tag_type */
/** @var string $q */
$canEdit = !empty($canEdit);
$tag_type = (string)($tag_type ?? '');
$q = (string)($q ?? '');
?>
<section class="page-head">
  <p class="lede"><?= te('social.material_tags.lede') ?></p>
</section>

<form class="filters" method="get" action="/social/material-tags" data-auto-filter>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('social.backlog.filter.q') ?>" data-filter-debounce>
  <select name="tag_type" data-auto-submit>
    <option value=""><?= te('social.material_tags.filter.type_all') ?></option>
    <?php foreach (SocialMaterialTagsRepository::TYPES as $tp): ?>
      <option value="<?= e($tp) ?>"<?= $tag_type === $tp ? ' selected' : '' ?>><?= te('social.tag_type.' . $tp) ?></option>
    <?php endforeach; ?>
  </select>
</form>

<?php if ($canEdit): ?>
<form method="post" class="form-grid" style="margin-bottom:1.5rem">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="create">
  <fieldset>
    <legend><?= te('social.material_tags.add') ?></legend>
    <label><?= te('social.material_tags.field.name') ?>
      <input type="text" name="name" required maxlength="128">
    </label>
    <label><?= te('social.material_tags.field.slug') ?>
      <input type="text" name="slug" maxlength="128" placeholder="<?= te('social.material_tags.field.slug_hint') ?>">
    </label>
    <label><?= te('social.material_tags.field.tag_type') ?>
      <select name="tag_type">
        <?php foreach (SocialMaterialTagsRepository::TYPES as $tp): ?>
          <option value="<?= e($tp) ?>"><?= te('social.tag_type.' . $tp) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('social.material_tags.field.notes') ?>
      <input type="text" name="notes">
    </label>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('social.btn.create') ?></button>
  </div>
</form>
<?php endif; ?>

<?php if ($items === []): ?>
  <p class="muted"><?= te('social.material_tags.empty') ?></p>
<?php else: ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th>ID</th>
        <th><?= te('social.material_tags.field.name') ?></th>
        <th><?= te('social.material_tags.field.tag_type') ?></th>
        <th><?= te('social.material_tags.col.materials') ?></th>
        <?php if ($canEdit): ?><th></th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $t): ?>
        <tr>
          <td class="muted"><?= (int)$t['id'] ?></td>
          <td><?= e((string)$t['name']) ?> <span class="muted"><?= e((string)$t['slug']) ?></span></td>
          <td><?= te('social.tag_type.' . (string)$t['tag_type']) ?></td>
          <td><?= (int)($t['materials_count'] ?? 0) ?></td>
          <?php if ($canEdit): ?>
          <td>
            <form method="post" class="inline" onsubmit="return confirm(<?= tj('social.confirm.delete') ?>);">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
              <button type="submit" class="btn-secondary"><?= te('core.common.delete') ?></button>
            </form>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
