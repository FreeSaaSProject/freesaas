<?php
declare(strict_types=1);
/** @var array<string,mixed> $csr */
/** @var array<string,array{readable?:bool}> $mtls */
$csr = is_array($csr ?? null) ? $csr : [];
$mtls = is_array($mtls ?? null) ? $mtls : [];
?>
<?php if (!empty($csr['readable'])): ?>
  <?php if (empty($csr['innle_ok'])): ?>
    <div class="flash flash-warn"><?= te('banks_alfa_ul.csr.innle_bad') ?></div>
  <?php else: ?>
    <p><a class="btn-secondary" href="/banks/settings/csr?action=download"><?= te('banks_alfa_ul.csr.download') ?></a></p>
  <?php endif; ?>
  <p class="muted"><code><?= e((string)($csr['subject'] ?? '')) ?></code></p>
<?php endif; ?>
<form method="post" class="form-grid">
  <input type="hidden" name="wizard_action" value="csr_generate">
  <input type="hidden" name="provider" value="alfa_ul">
  <label><?= te('banks_alfa_ul.csr.org') ?>
    <input name="organization" required>
  </label>
  <label><?= te('banks_alfa_ul.csr.inn') ?>
    <input name="inn" required pattern="\d{10}|\d{12}">
  </label>
  <label><?= te('banks_alfa_ul.csr.cn') ?>
    <input name="common_name">
  </label>
  <label><?= te('banks_alfa_ul.csr.email') ?>
    <input type="email" name="email">
  </label>
  <?php if (!empty($mtls['key']['readable']) || (!empty($csr['readable']) && empty($csr['innle_ok']))): ?>
    <label class="check"><input type="checkbox" name="force" value="1"<?= empty($csr['innle_ok']) && !empty($csr['readable']) ? ' checked' : '' ?>> <?= te('banks_alfa_ul.csr.force') ?></label>
  <?php endif; ?>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('banks_alfa_ul.csr.generate') ?></button>
  </div>
</form>
