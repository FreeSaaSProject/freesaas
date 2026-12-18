<?php
declare(strict_types=1);
/** @var list<array{id:string,title:string,ready:bool,ready_note:string,custom?:bool,shipped?:bool,def_id?:int,enabled?:bool,shared?:bool,share_token?:string,share_label?:string,share_expires?:int}> $families */
/** @var bool $canManage */
/** @var bool $canDirector */
/** @var bool $showDisabled */
/** @var int $disabledCount */
/** @var bool $importOpen */
/** @var string $flash */
/** @var string $flashKind */
$canManage = !empty($canManage);
$canDirector = !empty($canDirector);
$showDisabled = !empty($showDisabled);
$disabledCount = (int)($disabledCount ?? 0);
$importOpen = !empty($importOpen);
$flashKind = ($flashKind ?? 'ok') === 'err' ? 'err' : 'ok';
?>
<?php if ($flash !== ''): ?>
  <p class="<?= $flashKind === 'err' ? 'flash-err' : 'flash-ok' ?>"><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($canManage): ?>
  <p class="bi-family-actions">
    <?php if (!$showDisabled): ?>
      <a class="btn-primary" href="/bi/families/new"><?= te('bi.index.new_family') ?></a>
      <a class="btn-secondary" href="/bi/shares"><?= te('bi.index.shares') ?></a>
      <?php if ($canDirector): ?>
        <button type="button" class="btn-secondary" id="bi-import-toggle"
                aria-expanded="<?= $importOpen ? 'true' : 'false' ?>"
                aria-controls="bi-import-panel">
          <?= te('bi.family.import') ?>
        </button>
      <?php endif; ?>
    <?php else: ?>
      <a class="btn-secondary" href="/bi"><?= te('bi.index.back_active') ?></a>
    <?php endif; ?>
  </p>
  <?php if ($canDirector && !$showDisabled): ?>
    <div id="bi-import-panel" class="bi-import-box" <?= $importOpen ? '' : 'hidden' ?>>
      <form method="post" action="/bi" enctype="multipart/form-data">
        <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
        <input type="hidden" name="action" value="import">
        <h2 class="bi-import-title"><?= te('bi.family.import_title') ?></h2>
        <p class="muted"><?= te('bi.family.import_hint') ?></p>
        <div class="bi-run-grid">
          <label><?= te('bi.family.import_file') ?>
            <input type="file" name="recipe_file" accept=".json,application/json" required>
          </label>
          <label><?= te('bi.family.id') ?>
            <input type="text" name="family_id" pattern="[a-z][a-z0-9_]*" maxlength="64"
                   placeholder="<?= te('bi.family.import_id_ph') ?>">
          </label>
          <label><?= te('bi.family.name') ?>
            <input type="text" name="name" maxlength="255" placeholder="<?= te('bi.family.import_name_ph') ?>">
          </label>
        </div>
        <button type="submit" class="btn-secondary"><?= te('bi.family.import_submit') ?></button>
      </form>
    </div>
  <?php endif; ?>
  <?php if ($showDisabled): ?>
    <p class="lede"><?= te('bi.index.disabled_lede') ?></p>
  <?php endif; ?>
<?php else: ?>
  <p class="lede"><?= te('bi.index.shared_lede') ?></p>
<?php endif; ?>

<?php if ($families === []): ?>
  <p class="muted"><?= te(
      $showDisabled
          ? 'bi.empty.disabled'
          : ($canManage ? 'bi.empty.families' : 'bi.empty.shared')
  ) ?></p>
<?php else: ?>
  <table class="data-table">
    <thead>
      <tr>
        <th><?= te('bi.shares.family') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($families as $f): ?>
      <?php
        $ready = !empty($f['ready']);
        $shareToken = trim((string)($f['share_token'] ?? ''));
        $href = '/bi/run?family=' . rawurlencode($f['id']);
        if ($shareToken !== '') {
            $href .= '&share=' . rawurlencode($shareToken);
        }
        $editHref = '/bi/families/' . rawurlencode($f['id']);
        $shipped = !empty($f['shipped']);
        $custom = !empty($f['custom']);
        $defId = (int)($f['def_id'] ?? 0);
      ?>
      <tr>
        <td>
          <?php if ($showDisabled && $canManage): ?>
            <a href="<?= e($editHref) ?>"><strong><?= e($f['title']) ?></strong></a>
          <?php elseif ($ready): ?>
            <a href="<?= e($href) ?>"><strong><?= e($f['title']) ?></strong></a>
          <?php else: ?>
            <strong><?= e($f['title']) ?></strong>
          <?php endif; ?>
          <?php if ($canManage): ?>
            <div class="muted mono">
              <a href="<?= e($editHref) ?>"><?= e($f['id']) ?></a>
              <?php if ($shipped): ?> · <?= te('bi.family.badge_shipped') ?><?php endif; ?>
              <?php if ($custom): ?> · <?= te('bi.family.badge_custom') ?><?php endif; ?>
              <?php if ($shipped && $defId > 0 && !$showDisabled): ?> · <?= te('bi.family.badge_override') ?><?php endif; ?>
              <?php if ($showDisabled): ?> · <?= te('bi.family.badge_disabled') ?><?php endif; ?>
            </div>
          <?php endif; ?>
          <?php if (!empty($f['share_label'])): ?>
            <div class="muted"><?= e((string)$f['share_label']) ?></div>
          <?php endif; ?>
          <?php if (!$canManage && (int)($f['share_expires'] ?? 0) > 0): ?>
            <div class="muted"><?= te('bi.share.expires') ?>: <?= e(date('Y-m-d H:i', (int)$f['share_expires'])) ?></div>
          <?php endif; ?>
          <?php if (!$ready && $f['ready_note'] !== ''): ?>
            <div class="muted"><?= e($f['ready_note']) ?></div>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>

<?php if ($canManage && !$showDisabled && $disabledCount > 0): ?>
  <p class="bi-disabled-link muted">
    <a href="/bi?disabled=1"><?= te('bi.index.show_disabled') ?></a>
    (<?= (int)$disabledCount ?>)
  </p>
<?php endif; ?>
