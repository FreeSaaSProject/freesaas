<?php
declare(strict_types=1);
/** @var list<array{id:string,label:string}> $items */
/** @var string $label */
/** @var bool $nav_only */
if ($items === []) {
    return;
}
$navOnly = !empty($nav_only);
?>
<?php if (!$navOnly): ?>
<nav class="blog-toc" aria-label="<?= e($label) ?>">
  <p class="blog-toc__title"><?= e($label) ?></p>
<?php endif; ?>
  <ol class="blog-toc__list">
    <?php foreach ($items as $item): ?>
      <li><a href="#<?= e((string)$item['id']) ?>"><?= e((string)$item['label']) ?></a></li>
    <?php endforeach; ?>
  </ol>
<?php if (!$navOnly): ?>
</nav>
<?php endif; ?>
