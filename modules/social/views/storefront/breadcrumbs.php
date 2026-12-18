<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $breadcrumbs */
if ($breadcrumbs === []) {
    return;
}
?>
<nav class="blog-breadcrumbs" aria-label="breadcrumb">
  <ol>
    <?php foreach ($breadcrumbs as $crumb): ?>
      <li>
        <?php if (!empty($crumb['href']) && empty($crumb['current'])): ?>
          <a href="<?= e((string)$crumb['href']) ?>"><?= e((string)($crumb['label'] ?? '')) ?></a>
        <?php else: ?>
          <span<?= !empty($crumb['current']) ? ' class="is-current"' : '' ?>><?= e((string)($crumb['label'] ?? '')) ?></span>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ol>
</nav>
