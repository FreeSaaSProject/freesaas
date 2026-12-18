<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
?>
<form method="post" class="form-grid form-wide" style="margin-bottom:1.5rem">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="create">
  <fieldset>
    <legend><?= te('social.hashtags.add') ?></legend>
    <label><?= te('social.hashtags.field.name') ?>
      <input type="text" name="name" required maxlength="128">
    </label>
    <label><?= te('social.hashtags.field.name_ru') ?>
      <input type="text" name="name_ru" maxlength="128">
    </label>
    <label><?= te('social.hashtags.field.name_en') ?>
      <input type="text" name="name_en" maxlength="128">
    </label>
    <label><?= te('social.hashtags.field.slug') ?>
      <input type="text" name="slug" maxlength="128">
    </label>
    <label><?= te('social.hashtags.field.notes') ?>
      <textarea name="notes" rows="2"></textarea>
    </label>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('social.hashtags.add') ?></button>
  </div>
</form>

<?php if ($items === []): ?>
  <p class="muted"><?= te('social.hashtags.empty') ?></p>
<?php else: ?>
  <div class="stack" style="display:grid;gap:1.25rem">
    <?php foreach ($items as $h): ?>
      <?php
        $names = is_array($h['names'] ?? null) ? $h['names'] : [];
        $nameRu = (string)($names['ru'] ?? '');
        $nameEn = (string)($names['en'] ?? '');
      ?>
      <form method="post" class="form-grid form-wide" style="border:1px solid var(--line,#ddd);padding:1rem;border-radius:8px">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
        <fieldset>
          <legend>#<?= e((string)$h['name']) ?></legend>
          <label><?= te('social.hashtags.field.name') ?>
            <input type="text" name="name" required maxlength="128" value="<?= e((string)$h['name']) ?>">
          </label>
          <label><?= te('social.hashtags.field.name_ru') ?>
            <input type="text" name="name_ru" maxlength="128" value="<?= e($nameRu) ?>">
          </label>
          <label><?= te('social.hashtags.field.name_en') ?>
            <input type="text" name="name_en" maxlength="128" value="<?= e($nameEn) ?>">
          </label>
          <label><?= te('social.hashtags.field.slug') ?>
            <input type="text" name="slug" maxlength="128" value="<?= e((string)$h['slug']) ?>">
          </label>
          <label><?= te('social.hashtags.field.notes') ?>
            <textarea name="notes" rows="2"><?= e((string)($h['notes'] ?? '')) ?></textarea>
          </label>
        </fieldset>
        <div class="page-actions">
          <button type="submit" class="btn-primary"><?= te('social.hashtags.btn.update') ?></button>
        </div>
      </form>
      <form method="post" class="inline-form" onsubmit="return confirm(<?= tj('social.confirm.delete') ?>)" style="margin-top:-.75rem">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
        <button type="submit" class="btn-danger"><?= te('social.btn.delete') ?></button>
      </form>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
