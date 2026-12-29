<?php
declare(strict_types=1);
/**
 * Queue matrix of a configuration (deal card panel and the scope page).
 *
 * @var array{modules:array<string,array<string,mixed>>} $catalog
 * @var array{items:array<string,array<string,mixed>>,queues:array<string,list<string>>} $resolved
 */
?>
<div class="cfgr-matrix">
<?php foreach (ConfiguratorEngine::QUEUES as $queue):
    $ids = $resolved['queues'][$queue] ?? [];
    if ($ids === []) {
        continue;
    } ?>
  <div class="cfgr-matrix-row cfgr-q-<?= e($queue) ?>">
    <div class="cfgr-matrix-head"><?= te('configurator.queue.' . $queue) ?> <span class="muted"><?= count($ids) ?></span></div>
    <div class="cfgr-matrix-items">
      <?php foreach ($ids as $id):
          $m = $catalog['modules'][$id];
          $auto = ($resolved['items'][$id]['origin'] ?? '') === 'dependency'; ?>
        <span class="cfgr-pill<?= $auto ? ' is-auto' : '' ?>"<?= $auto ? ' title="' . te('configurator.matrix.auto') . '"' : '' ?>><?= e((string)$m['title']) ?></span>
      <?php endforeach; ?>
    </div>
  </div>
<?php endforeach; ?>
</div>
