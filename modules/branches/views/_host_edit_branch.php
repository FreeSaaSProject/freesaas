<?php
declare(strict_types=1);
/** @var array<int,string> $branchOptions */
/** @var int $selectedBranchId */
/** @var bool $canEdit */
?>
<fieldset>
  <legend><?= te('branches.host_edit.sec') ?></legend>
  <label><?= te('branches.host_edit.field') ?>
    <select name="id_branch"<?= !$canEdit ? ' disabled' : '' ?>>
      <option value="0"<?= $selectedBranchId === 0 ? ' selected' : '' ?>><?= te('branches.host_edit.none') ?></option>
      <?php foreach ($branchOptions as $bid => $bname): ?>
        <option value="<?= (int)$bid ?>"<?= $selectedBranchId === (int)$bid ? ' selected' : '' ?>><?= e($bname) ?></option>
      <?php endforeach; ?>
    </select>
    <span class="muted"><?= te('branches.host_edit.hint') ?></span>
  </label>
</fieldset>
