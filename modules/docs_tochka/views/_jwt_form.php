<?php
declare(strict_types=1);
/** @var bool $jwtSet */
?>
<details class="docs-tochka-more">
  <summary><?= te($jwtSet ? 'docs_tochka.wizard.jwt.replace' : 'docs_tochka.wizard.jwt.use') ?></summary>
  <p class="form-hint"><?= te('docs_tochka.settings.jwt_hint') ?></p>
  <form method="post" action="/docs-tochka/setup" class="form-grid">
    <input type="hidden" name="action" value="save_jwt">
    <label><?= te('docs_tochka.settings.invoice_jwt') ?>
      <input type="password" name="invoice_jwt" value="" autocomplete="new-password" required>
    </label>
    <div class="page-actions">
      <button class="btn-secondary" type="submit"><?= te('core.common.save') ?></button>
    </div>
  </form>
</details>
