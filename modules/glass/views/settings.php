<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** @var string $message */
/** @var string $error */
/** @var string $mode */
/** @var bool $preview */
$opts = [
    'off' => ['glass.set.mode.off', 'glass.set.mode.off_hint'],
    'preview' => ['glass.set.mode.preview', 'glass.set.mode.preview_hint'],
    'on' => ['glass.set.mode.on', 'glass.set.mode.on_hint'],
];
?>
<section class="page-head">
  <h1><?= te('glass.set.title') ?></h1>
  <p class="lede"><?= te('glass.set.lede') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <fieldset class="lg-modes">
    <legend><?= te('glass.set.mode') ?></legend>
    <?php foreach ($opts as $val => [$label, $hint]): ?>
      <label class="check lg-mode">
        <input type="radio" name="mode" value="<?= e($val) ?>"<?= $mode === $val ? ' checked' : '' ?>>
        <span><strong><?= te($label) ?></strong><br><span class="muted"><?= te($hint) ?></span></span>
      </label>
    <?php endforeach; ?>
  </fieldset>
  <div class="actions">
    <button type="submit" class="btn-primary"><?= te('glass.set.save') ?></button>
    <?php if ($mode === 'preview'): ?>
      <?php if ($preview): ?>
        <a class="btn-secondary" href="/glass/preview?off=1&amp;back=%2Fglass"><?= te('glass.chip.turn_off') ?></a>
      <?php else: ?>
        <a class="btn-secondary" href="/glass/preview?on=1&amp;back=%2Fglass"><?= te('glass.chip.turn_on') ?></a>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</form>

<p class="muted"><?= te('glass.set.rollback') ?></p>

<?php
/** @var string $ny */
/** @var string $nyUntil */
/** @var bool $nyExpired */
/** @var bool $nyActive */
/** @var string $nyTry */
// Новогоднее оформление (lib/GlassNewYear.php). Темы «скоро» — ещё не готовы, выбрать нельзя.
$nyOpts = ['off' => ['glass.ny.off', 'glass.ny.off_hint', false]];
foreach (GlassNewYear::THEMES as $key => $_name) {
    $nyOpts[$key] = ['glass.ny.' . $key, 'glass.ny.' . $key . '_hint', false];
}
foreach (['classic', 'gold'] as $key) {
    if (!isset($nyOpts[$key])) {
        $nyOpts[$key] = ['glass.ny.' . $key, 'glass.ny.soon', true];
    }
}
?>
<style>
  /* Образцы новогодних тем (видны и при выключенной теме) */
  .lg-ny-title { margin-top: 2rem; scroll-margin-top: 1rem; }
  .lg-ny-opt { align-items: center; }
  .lg-ny-swatch { flex: none; width: 3.2rem; height: 2.2rem; border-radius: 8px; border: 1px solid var(--line); background: var(--bg2, #e5e5ea); }
  .lg-ny-opt[data-ny="off"] .lg-ny-swatch { background: linear-gradient(135deg, var(--bg1, #fff), var(--bg2, #e5e5ea)); }
  .lg-ny-opt[data-ny="frost"] .lg-ny-swatch {
    background: url("/modules/glass/assets/img/ny/frost/fir-sprig.svg?v=5") right -12px top -10px / 56px auto no-repeat,
      linear-gradient(135deg, #e8f2ff, #9ccbff 55%, #0a6fc4);
  }
  .lg-ny-opt[data-ny="classic"] .lg-ny-swatch {
    background: url("/modules/glass/assets/img/ny/classic/fir-sprig.svg?v=1") right -12px top -10px / 56px auto no-repeat,
      linear-gradient(135deg, #fbf5ea, #c8202a 55%, #1d5c3a);
  }
  .lg-ny-opt[data-ny="gold"] .lg-ny-swatch {
    background: url("/modules/glass/assets/img/ny/gold/moon.svg?v=1") right 5px top 4px / 22px auto no-repeat,
      radial-gradient(circle at 22% 70%, rgba(255, 214, 130, 0.9) 0 1px, transparent 2px),
      radial-gradient(circle at 48% 30%, rgba(255, 214, 130, 0.8) 0 1px, transparent 2px),
      linear-gradient(135deg, #0c1536, #1c2c5c 60%, #b8892e);
  }
  .lg-ny-opt:has(input:disabled) { cursor: default; }
  .lg-ny-form input[type="date"] { max-width: 12rem; }
</style>
<h2 id="ny" class="lg-ny-title"><?= te('glass.ny.title') ?></h2>
<p class="lede"><?= te('glass.ny.lede') ?></p>
<?php if ($mode === 'off'): ?><div class="flash flash-warn"><?= te('glass.ny.needs_glass') ?></div><?php endif; ?>
<?php if ($ny !== 'off' && $nyExpired): ?><div class="flash flash-warn"><?= te('glass.ny.expired') ?></div><?php endif; ?>
<form method="post" class="form-grid lg-ny-form">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <input type="hidden" name="action" value="set_ny">
  <fieldset class="lg-modes lg-ny-themes">
    <legend><?= te('glass.ny.theme') ?></legend>
    <?php foreach ($nyOpts as $val => [$label, $hint, $soon]): ?>
      <label class="check lg-mode lg-ny-opt" data-ny="<?= e($val) ?>">
        <input type="radio" name="ny" value="<?= e($val) ?>"<?= $ny === $val ? ' checked' : '' ?><?= $soon ? ' disabled' : '' ?>>
        <span class="lg-ny-swatch" aria-hidden="true"></span>
        <span><strong><?= te($label) ?></strong><br><span class="muted"><?= te($hint) ?></span></span>
      </label>
    <?php endforeach; ?>
  </fieldset>
  <?php if (!$nyActive && $mode !== 'off'): ?>
    <p class="lg-ny-try">
      <?php foreach (GlassNewYear::THEMES as $key => $_name): ?>
        <?php if ($nyTry === $key): ?>
          <a class="btn-secondary" href="/glass?ny_try=off"><?= te('glass.ny.try_stop') ?></a>
        <?php else: ?>
          <a class="btn-secondary" href="/glass?ny_try=<?= e($key) ?>"><?= te('glass.ny.try') ?>: <?= te('glass.ny.' . $key) ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
      <br><span class="muted"><?= te('glass.ny.try_hint') ?></span>
    </p>
  <?php endif; ?>
  <label>
    <span><?= te('glass.ny.until') ?></span>
    <input type="date" name="ny_until" value="<?= e($nyUntil) ?>" required>
  </label>
  <p class="muted"><?= te('glass.ny.personal') ?></p>
  <div class="actions">
    <button type="submit" class="btn-primary"><?= te('glass.set.save') ?></button>
  </div>
</form>
