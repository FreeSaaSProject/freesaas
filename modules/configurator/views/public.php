<?php
declare(strict_types=1);
/** @var string $title @var string $mode not_found|widget @var string|null $lede @var string|null $slot trusted mount point (ConfiguratorWidget::slot) */
?>
<main class="auth-stage<?= $mode === 'widget' ? ' cfgr-public' : '' ?>"><div class="auth-panel cfgr-public-panel">
  <h1><?= e($title) ?></h1>
<?php if ($mode === 'not_found'): ?>
  <p class="muted"><?= te('configurator.link.dead') ?></p>
<?php else: ?>
  <?php if (!empty($lede)): ?><p class="muted"><?= e((string)$lede) ?></p><?php endif; ?>
  <?= (string)($slot ?? '') ?>
<?php endif; ?>
</div></main>
