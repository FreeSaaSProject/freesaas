<?php
declare(strict_types=1);
?>
<ol class="banks-wizard-checklist">
  <li><?= te('banks_alfa_ul.setup.prod_check1') ?></li>
  <li><?= te('banks_alfa_ul.setup.prod_check2') ?>: <code class="banks-redirect-code"><?= e(BanksConfig::oauthRedirectUri('alfa_ul')) ?></code></li>
  <li><?= te('banks_alfa_ul.setup.prod_check3') ?></li>
</ol>
<form method="post" class="page-actions">
  <input type="hidden" name="step_id" value="prod_integration">
  <button type="submit" name="wizard_action" value="done" class="btn-primary"><?= te('banks.setup.mark_done') ?></button>
</form>
