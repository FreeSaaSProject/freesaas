<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var bool $canManage */
/** @var string $defaultPack */
/** @var list<array<string,mixed>> $packs */
/** @var array{pack:string,ny:string} $resolved */
?>
<section class="page-head">
  <p class="lede"><?= te('appearance.lede') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<p class="muted">
  <?= te('appearance.field.active_now') ?>:
  <code><?= e($resolved['pack'] !== '' ? $resolved['pack'] : 'stock') ?></code>
</p>

<form method="post" class="form-grid form-wide" <?= $canManage ? '' : 'onsubmit="return false"' ?>>
  <input type="hidden" name="action" value="save">
  <fieldset>
    <legend><?= te('appearance.sec.defaults') ?></legend>
    <label><?= te('appearance.field.default_pack') ?>
      <select name="default_pack" <?= $canManage ? '' : 'disabled' ?>>
        <option value=""<?= $defaultPack === '' ? ' selected' : '' ?>><?= e(t('appearance.pack.stock')) ?></option>
        <?php foreach ($packs as $p): ?>
          <option value="<?= e($p['id']) ?>"<?= $defaultPack === $p['id'] ? ' selected' : '' ?>><?= e(t($p['name'])) ?> (<?= e($p['id']) ?>)</option>
        <?php endforeach; ?>
      </select>
      <span class="field-hint muted"><?= te('appearance.field.default_pack_hint') ?></span>
    </label>
  </fieldset>
  <?php if ($canManage): ?>
    <div class="page-actions">
      <button type="submit" class="btn-primary"><?= te('appearance.btn.save') ?></button>
    </div>
  <?php endif; ?>
</form>

<section class="form-wide">
  <h2><?= te('appearance.sec.packs') ?></h2>
  <div class="appearance-pack-grid">
    <?php foreach ($packs as $p): ?>
      <?php $isDefault = $p['id'] === $defaultPack; ?>
      <article class="appearance-pack-card">
        <div>
          <input type="radio" disabled<?= $isDefault ? ' checked' : '' ?> aria-label="<?= e($p['id']) ?>">
        </div>
        <div>
          <div class="appearance-pack-meta">
            <strong><?= e(t($p['name'])) ?></strong>
            <code><?= e($p['id']) ?></code>
            <span class="muted">v<?= e($p['version']) ?></span>
            <span class="muted"><?= te('appearance.source.' . $p['source']) ?></span>
            <?php if ($isDefault): ?>
              <span class="pill"><?= te('appearance.badge.default') ?></span>
            <?php endif; ?>
          </div>
          <?php if ($p['description'] !== ''): ?>
            <p class="muted"><?= e(t($p['description'])) ?></p>
          <?php endif; ?>
        </div>
        <div class="appearance-pack-actions">
          <?php if ($canManage): ?>
            <a class="btn-secondary btn-sm" href="/appearance/export/<?= e(rawurlencode($p['id'])) ?>"><?= te('appearance.btn.export') ?></a>
            <?php if (AppearancePacks::canDelete($p['id'])): ?>
              <form method="post" class="inline-form" onsubmit="return confirm(<?= tj('appearance.confirm_delete', ['id' => $p['id']]) ?>);">
                <input type="hidden" name="action" value="delete_pack">
                <input type="hidden" name="pack_id" value="<?= e($p['id']) ?>">
                <button type="submit" class="btn-secondary btn-sm"><?= te('appearance.btn.delete') ?></button>
              </form>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
</section>

<?php if ($canManage): ?>
  <form method="post" enctype="multipart/form-data" class="form-grid form-wide">
    <input type="hidden" name="action" value="upload_pack">
    <fieldset>
      <legend><?= te('appearance.sec.upload') ?></legend>
      <p class="muted"><?= te('appearance.upload.hint') ?></p>
      <label>
        <input type="file" name="pack_zip" accept=".zip,application/zip" required>
      </label>
    </fieldset>
    <div class="page-actions">
      <button type="submit" class="btn-primary"><?= te('appearance.btn.upload') ?></button>
    </div>
  </form>
<?php endif; ?>
