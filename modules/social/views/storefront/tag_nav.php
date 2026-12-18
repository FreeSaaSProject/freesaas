<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $tags */
/** @var string $all_href */
/** @var string $all_label */
/** @var bool $show_all */
if ($tags === [] && empty($show_all)) {
    return;
}
?>
<nav class="blog-tag-nav" aria-label="<?= e($all_label) ?>">
  <?php if (!empty($show_all)): ?>
    <a class="blog-tag-chip<?= empty($tags) || !array_filter($tags, static fn ($t) => !empty($t['active'])) ? ' is-active' : '' ?>"
       href="<?= e($all_href) ?>"><?= e($all_label) ?></a>
  <?php endif; ?>
  <?php foreach ($tags as $tag): ?>
    <a class="blog-tag-chip<?= !empty($tag['active']) ? ' is-active' : '' ?>"
       href="<?= e((string)($tag['href'] ?? '#')) ?>">#<?= e((string)($tag['name'] ?? '')) ?></a>
  <?php endforeach; ?>
</nav>
