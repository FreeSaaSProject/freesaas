<?php
declare(strict_types=1);
/** @var array<string,mixed> $rule */
/** @var string $json */
/** @var string $error */
?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<p class="muted"><?= te('notify.json.lede') ?></p>
<form method="post" class="form-grid nf-form">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <label><?= te('notify.rule.recipe_json') ?>
    <textarea class="nf-code" name="recipe_json" rows="28" spellcheck="false" required><?= e($json) ?></textarea>
  </label>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-ghost" href="<?= (int)$rule['id'] > 0 ? '/notify/rules/' . (int)$rule['id'] . '/edit' : '/notify/rules/new' ?>"><?= te('notify.json.back') ?></a>
  </div>
</form>
