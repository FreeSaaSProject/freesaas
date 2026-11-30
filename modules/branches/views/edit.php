<?php
declare(strict_types=1);
/** @var bool $isNew */
/** @var array<string,mixed> $row */
/** @var array<int,string> $rootCategories */
/** @var array<string,string> $priceOptions */
/** @var string $message */
/** @var string $error */
$enabled = array_key_exists('enabled', $row) ? !empty($row['enabled']) : true;
$selectedRoots = [];
foreach ((array)($row['catalog_root_ids'] ?? []) as $rid) {
    $selectedRoots[(int)$rid] = true;
}
$curPrice = (string)($row['price_field'] ?? 'price');
?>
<section class="page-head">
  <div class="page-head-row">
    <h1><?= $isNew ? te('branches.edit.heading_new') : e((string)($row['name'] ?? '')) ?></h1>
    <?php if (!$isNew): ?>
    <div class="page-actions">
      <a class="btn-secondary" href="/branches/readiness"><?= te('branches.menu.readiness') ?></a>
      <a class="btn-secondary" href="/branches/<?= (int)($row['id'] ?? 0) ?>/catalog"><?= te('branches.edit.open_matrix') ?></a>
    </div>
    <?php endif; ?>
  </div>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide user-edit-form">
  <input type="hidden" name="form_submitted" value="1">
  <input type="hidden" name="catalog_roots_present" value="1">

  <fieldset>
    <legend><?= te('branches.edit.sec_main') ?></legend>
    <label><?= te('branches.col.name') ?>
      <input name="name" maxlength="255" value="<?= e((string)($row['name'] ?? '')) ?>" required>
    </label>
    <label><?= te('branches.col.code') ?>
      <input name="code" maxlength="64" value="<?= e((string)($row['code'] ?? '')) ?>" placeholder="center">
    </label>
    <label><?= te('branches.col.address') ?>
      <input name="address" maxlength="255" value="<?= e((string)($row['address'] ?? '')) ?>">
    </label>
    <label><?= te('branches.col.tel') ?>
      <input name="tel" maxlength="64" value="<?= e((string)($row['tel'] ?? '')) ?>">
    </label>
    <label><?= te('branches.col.num') ?>
      <input type="number" name="num" value="<?= e((string)($row['num'] ?? '0')) ?>">
    </label>
    <label class="check">
      <input type="checkbox" name="enabled" value="1"<?= $enabled ? ' checked' : '' ?>>
      <?= te('branches.col.enabled') ?>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('branches.edit.sec_hours') ?></legend>
    <p class="muted"><?= te('branches.edit.hours_hint') ?></p>
    <label><?= te('branches.edit.hour_start') ?>
      <input type="time" name="open_hm" value="<?= e((string)($row['open_hm'] ?? '')) ?>">
    </label>
    <label><?= te('branches.edit.hour_end') ?>
      <input type="time" name="close_hm" value="<?= e((string)($row['close_hm'] ?? '')) ?>">
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('branches.edit.sec_catalog') ?></legend>
    <label><?= te('branches.col.price_field') ?>
      <select name="price_field">
        <?php foreach ($priceOptions as $pf => $plabel): ?>
          <option value="<?= e($pf) ?>"<?= $curPrice === $pf ? ' selected' : '' ?>><?= e($plabel) ?></option>
        <?php endforeach; ?>
      </select>
      <span class="muted"><?= te('branches.edit.price_field_hint') ?></span>
    </label>

    <?php if ($rootCategories !== []): ?>
    <div>
      <div><strong><?= te('branches.edit.catalog_roots') ?></strong></div>
      <div class="muted"><?= te('branches.edit.catalog_roots_hint') ?></div>
      <div class="branch-roots-grid">
        <?php foreach ($rootCategories as $cid => $cname): ?>
          <label class="check">
            <input type="checkbox" name="catalog_root_ids[]" value="<?= (int)$cid ?>"<?= isset($selectedRoots[(int)$cid]) ? ' checked' : '' ?>>
            <?= e($cname) ?>
          </label>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
  </fieldset>

  <?php if (!empty($isFirstBranch)): ?>
  <fieldset>
    <label class="check"><input type="checkbox" name="attach_existing" value="1"<?= (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !empty($_POST['attach_existing'])) ? ' checked' : '' ?>> <?= te('branches.edit.attach_existing') ?></label>
    <p class="muted"><?= te('branches.edit.attach_existing_hint') ?></p>
  </fieldset>
  <?php endif; ?>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/branches"><?= te('core.common.cancel') ?></a>
  </div>
</form>

<?php if (empty($isNew) && empty($is_new)): ?>
<?= EntityDelete::form('branches', (int)($row['id'] ?? 0)) ?>
<?php endif; ?>
