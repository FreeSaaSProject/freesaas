<?php
declare(strict_types=1);
/** @var array{splits_enabled:int,accrual_enabled:int,directions_enabled:int} $values */
/** @var array{splits:int,accrual:int,directions:int} $usage */
/** @var string $error */
$splitsUsed = (int)($usage['splits'] ?? 0);
$accrualUsed = (int)($usage['accrual'] ?? 0);
$directionsUsed = (int)($usage['directions'] ?? 0);
$splitsLocked = $splitsUsed > 0 && !empty($values['splits_enabled']);
$accrualLocked = $accrualUsed > 0 && !empty($values['accrual_enabled']);
?>
<section class="page-head">
  <p class="lede"><?= te('ledger.settings.lede') ?></p>
</section>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid">
  <label class="check">
    <?php if ($splitsLocked): ?>
      <input type="hidden" name="splits_enabled" value="1">
      <input type="checkbox" value="1" checked disabled>
    <?php else: ?>
      <input type="hidden" name="splits_enabled" value="0">
      <input type="checkbox" name="splits_enabled" value="1"<?= !empty($values['splits_enabled']) ? ' checked' : '' ?>>
    <?php endif; ?>
    <?= te('ledger.settings.splits') ?>
  </label>
  <p class="muted"><?= te('ledger.settings.splits_hint') ?></p>
  <?php if ($splitsUsed > 0): ?>
    <p class="flash flash-warn">
      <?= e(t('ledger.settings.splits_used', ['n' => $splitsUsed])) ?>
      <a href="/ledger/moves?is_split=1"><?= te('ledger.settings.open_moves') ?></a>
    </p>
  <?php else: ?>
    <p class="muted"><?= te('ledger.settings.splits_unused') ?></p>
  <?php endif; ?>

  <label class="check">
    <?php if ($accrualLocked): ?>
      <input type="hidden" name="accrual_enabled" value="1">
      <input type="checkbox" value="1" checked disabled>
    <?php else: ?>
      <input type="hidden" name="accrual_enabled" value="0">
      <input type="checkbox" name="accrual_enabled" value="1"<?= !empty($values['accrual_enabled']) ? ' checked' : '' ?>>
    <?php endif; ?>
    <?= te('ledger.settings.accrual') ?>
  </label>
  <p class="muted"><?= te('ledger.settings.accrual_hint') ?></p>
  <?php if ($accrualUsed > 0): ?>
    <p class="flash flash-warn">
      <?= e(t('ledger.settings.accrual_used', ['n' => $accrualUsed])) ?>
      <a href="/ledger/moves?accrual=1"><?= te('ledger.settings.open_moves') ?></a>
    </p>
  <?php else: ?>
    <p class="muted"><?= te('ledger.settings.accrual_unused') ?></p>
  <?php endif; ?>

  <label class="check">
    <input type="hidden" name="directions_enabled" value="0">
    <input type="checkbox" name="directions_enabled" value="1"<?= !empty($values['directions_enabled']) ? ' checked' : '' ?>>
    <?= te('ledger.settings.directions') ?>
  </label>
  <p class="muted"><?= te('ledger.settings.directions_hint') ?></p>
  <?php if ($directionsUsed > 0): ?>
    <p class="muted"><?= e(t('ledger.settings.directions_used', ['n' => $directionsUsed])) ?></p>
  <?php else: ?>
    <p class="muted"><?= te('ledger.settings.directions_unused') ?></p>
  <?php endif; ?>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>
