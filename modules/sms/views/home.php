<?php
declare(strict_types=1);
/** @var array<string,mixed> $status */
?>
<section class="page-head">
  <p class="lede"><?= te('sms.home.lede') ?></p>
</section>
<p><?= te('sms.home.provider') ?>: <?= e((string)($status['provider'] ?? '—')) ?></p>
<div class="page-actions">
  <a class="btn-primary" href="/sms/sends"><?= te('sms.menu.sends') ?></a>
  <a class="btn-ghost" href="/sms/settings"><?= te('sms.menu.settings') ?></a>
</div>
