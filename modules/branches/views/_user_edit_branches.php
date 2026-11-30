<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $branches */
/** @var array<int,true> $selectedMap */
/** @var int $defaultBranchId */
/** @var bool $allByRole */
?>
<fieldset>
  <legend><?= te('branches.user_edit.sec') ?></legend>
  <input type="hidden" name="branches_user_section" value="1">
  <p class="muted"><?= te('branches.user_edit.hint') ?></p>
  <?php if ($allByRole): ?>
    <p><strong><?= te('branches.user_edit.all_by_role') ?></strong></p>
  <?php endif; ?>
  <?php foreach ($branches as $b):
    $bid = (int)$b['id'];
    $checked = isset($selectedMap[$bid]);
  ?>
    <div style="display:flex;align-items:center;gap:1rem;margin-bottom:0.35rem;">
      <label class="check" style="margin:0;">
        <input type="checkbox" name="staff_branch_ids[]" value="<?= $bid ?>"<?= $checked ? ' checked' : '' ?>>
        <?= e((string)$b['name']) ?><?= empty($b['enabled']) ? ' <span class="muted">(' . te('core.common.no') . ')</span>' : '' ?>
      </label>
      <label class="check muted" style="margin:0;font-size:0.85em;">
        <input type="radio" name="staff_default_branch_id" value="<?= $bid ?>"<?= $defaultBranchId === $bid ? ' checked' : '' ?>>
        <?= te('branches.user_edit.default') ?>
      </label>
    </div>
  <?php endforeach; ?>
</fieldset>
