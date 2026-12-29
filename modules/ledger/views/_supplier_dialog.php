<?php
declare(strict_types=1);
/** @var bool $supplierDialogAttach true: set on the move and reload; false: pick in the move form */
?>
<dialog class="ledger-supplier-dialog" data-ledger-supplier-dialog data-error="<?= te('ledger.supplier_quick.err.failed') ?>">
  <form method="post" action="/ledger/moves/supplier" class="ledger-supplier-dialog-form">
    <?= Csrf::field() ?>
    <input type="hidden" name="move_id" value="0">
    <input type="hidden" name="attach" value="<?= $supplierDialogAttach ? 1 : 0 ?>">
    <input type="hidden" name="flash" value="<?= $supplierDialogAttach ? 1 : 0 ?>">
    <h2><?= te('ledger.supplier_quick.title') ?></h2>
    <p class="muted" data-ledger-supplier-source hidden></p>
    <label><?= te('suppliers.col.name') ?>
      <input type="text" name="name" maxlength="40" required autocomplete="off">
    </label>
    <label><?= te('suppliers.col.inn') ?>
      <input type="text" name="inn" maxlength="40" inputmode="numeric" autocomplete="off">
    </label>
    <div class="flash flash-warn" data-ledger-supplier-error hidden></div>
    <div class="page-actions">
      <button type="submit" class="btn-primary"><?= te('ledger.supplier_quick.submit') ?></button>
      <button type="button" class="btn-secondary" data-ledger-supplier-cancel><?= te('core.common.cancel') ?></button>
    </div>
  </form>
</dialog>
