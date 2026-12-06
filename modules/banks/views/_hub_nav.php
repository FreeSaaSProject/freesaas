<?php
declare(strict_types=1);
/** @var string $hubActive connections|import|settings */
$hubActive = (string)($hubActive ?? 'connections');
$canSettings = !empty($canSettings);
?>
<nav class="banks-hub-tabs" role="tablist" aria-label="<?= e(t('banks.hub.tabs_aria')) ?>">
  <a class="banks-hub-tab<?= $hubActive === 'connections' ? ' is-active' : '' ?>"
     role="tab" aria-selected="<?= $hubActive === 'connections' ? 'true' : 'false' ?>"
     href="/banks"><?= te('banks.hub.tab.connections') ?></a>
  <a class="banks-hub-tab<?= $hubActive === 'import' ? ' is-active' : '' ?>"
     role="tab" aria-selected="<?= $hubActive === 'import' ? 'true' : 'false' ?>"
     href="/banks?tab=import"><?= te('banks.hub.tab.import') ?></a>
  <?php if ($canSettings): ?>
  <a class="banks-hub-tab<?= $hubActive === 'settings' ? ' is-active' : '' ?>"
     role="tab" aria-selected="<?= $hubActive === 'settings' ? 'true' : 'false' ?>"
     href="/banks/settings"><?= te('banks.hub.tab.settings') ?></a>
  <?php endif; ?>
</nav>
