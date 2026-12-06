<?php
declare(strict_types=1);
/** @var array<string,mixed> $values */
/** @var string $error */
$mode = (string)($values['overdraft_mode'] ?? FundsOverdraft::MODE_ALLOW);
?>
<section class="page-head">
  <p class="lede"><?= te('funds.settings.lede') ?></p>
  <p class="muted"><?= te('funds.settings.ini_hint') ?></p>
</section>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid">
  <fieldset>
    <legend><?= te('funds.settings.sec.overdraft') ?></legend>
    <label><?= te('funds.settings.overdraft_mode') ?>
      <select name="overdraft_mode">
        <?php foreach (FundsOverdraft::MODES as $opt): ?>
          <option value="<?= e($opt) ?>"<?= $mode === $opt ? ' selected' : '' ?>><?= te('funds.settings.mode.' . $opt) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <ul class="muted">
      <?php foreach (FundsOverdraft::MODES as $opt): ?>
        <li><?= te('funds.settings.mode_hint.' . $opt) ?></li>
      <?php endforeach; ?>
    </ul>
    <p class="muted"><?= te('funds.settings.bank_hint') ?></p>
  </fieldset>
  <p class="muted"><?= te('funds.settings.robot_moved') ?></p>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>
