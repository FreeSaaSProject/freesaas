<?php
declare(strict_types=1);
/** @var int $currentBranchId */
/** @var bool $canViewAll */
/** @var bool $hasNetworkAccess */
/** @var array<int,string> $allowedBranches */
/** @var string $returnTo */
if ($allowedBranches === [] && !$canViewAll) {
    return;
}
?>
<div class="rail-branch-switcher">
  <form method="post" action="/branches/switch">
    <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
    <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
    <label class="rail-branch-label" for="rail-branch-select"><?= te('branches.switcher.label') ?></label>
    <select id="rail-branch-select" class="rail-branch-select" name="branch_id" onchange="this.form.submit()">
      <?php if ($canViewAll): ?>
        <option value="0"<?= $currentBranchId === 0 ? ' selected' : '' ?>>
          <?= $hasNetworkAccess ? te('branches.switcher.all') : te('branches.field.filter_all') ?>
        </option>
      <?php endif; ?>
      <?php foreach ($allowedBranches as $bid => $bname): ?>
        <option value="<?= (int)$bid ?>"<?= $currentBranchId === (int)$bid ? ' selected' : '' ?>><?= e($bname) ?></option>
      <?php endforeach; ?>
    </select>
  </form>
</div>
