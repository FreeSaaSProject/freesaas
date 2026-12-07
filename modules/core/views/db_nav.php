<?php
declare(strict_types=1);
/**
 * Section tabs for /db.
 *
 * @var string $dbTab create|dumps|schema|maint|inventory
 * @var int $pendingCount
 */
$dbTab = (string)($dbTab ?? 'create');
$pendingCount = (int)($pendingCount ?? 0);
$tabs = [
    'create' => ['/db?tab=create', 'core.db.tabs.create'],
    'dumps' => ['/db?tab=dumps', 'core.db.tabs.dumps'],
    'schema' => ['/db?tab=schema', 'core.db.tabs.schema'],
    'maint' => ['/db?tab=maint', 'core.db.tabs.maint'],
    'inventory' => ['/db?tab=inventory', 'core.db.tabs.inventory'],
];
?>
<nav class="type-tabs" aria-label="<?= te('core.db.tabs.aria') ?>">
  <?php foreach ($tabs as $id => [$href, $label]): ?>
    <a class="type-tab<?= $id === $dbTab ? ' is-active' : '' ?>" href="<?= e($href) ?>"
       <?= $id === $dbTab ? 'aria-current="page"' : '' ?>><?= te($label) ?><?php
        if ($id === 'schema' && $pendingCount > 0):
            ?> <span class="type-tab-count"><?= (int)$pendingCount ?></span><?php
        endif;
       ?></a>
  <?php endforeach; ?>
</nav>
