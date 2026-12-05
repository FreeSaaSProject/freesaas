<?php
declare(strict_types=1);
/** @var array{type:string,message:string}|null $flash */
/** @var array{liquidity_threshold:string,margin_threshold:string} $settings */
?>
<?php if (!empty($flash['message'])): ?>
  <div class="flash flash-<?= e((string)$flash['type'] === 'ok' ? 'ok' : 'warn') ?>"><?= e((string)$flash['message']) ?></div>
<?php endif; ?>

<section class="page-head">
  <div class="page-actions">
    <a class="btn-secondary" href="/abcd"><?= te('abcd.menu.matrix') ?></a>
  </div>
  <p class="lede"><?= te('abcd.settings.hint') ?></p>
</section>

<form method="post" class="form-grid form-wide" action="/abcd/settings">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <label>
    <?= te('abcd.settings.liquidity') ?>
    <input type="text" name="liquidity_threshold" value="<?= e((string)$settings['liquidity_threshold']) ?>" placeholder="<?= te('abcd.settings.median') ?>">
  </label>
  <label>
    <?= te('abcd.settings.margin') ?>
    <input type="text" name="margin_threshold" value="<?= e((string)$settings['margin_threshold']) ?>" placeholder="<?= te('abcd.settings.median') ?>">
  </label>
  <div class="page-actions">
    <button type="submit" class="btn"><?= te('abcd.settings.save') ?></button>
  </div>
</form>
