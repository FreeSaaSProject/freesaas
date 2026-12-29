<?php
declare(strict_types=1);
/** @var bool $on @var bool $canEdit */
?>
<label class="check">
  <input type="checkbox" name="configurator" value="1"<?= $on ? ' checked' : '' ?> <?= $canEdit ? '' : 'disabled' ?>>
  <?= te('configurator.host.field') ?>
</label>
<p class="muted"><?= te('configurator.host.hint') ?></p>
