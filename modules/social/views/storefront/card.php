<?php
declare(strict_types=1);
/** @var array<string,mixed> $item */
$href = (string)($item['href'] ?? '#');
$title = (string)($item['title'] ?? '');
$cover = (string)($item['cover_url'] ?? '');
$lazy = !empty($item['lazy']);
$tags = is_array($item['tags'] ?? null) ? $item['tags'] : [];
?>
<a class="blog-card" href="<?= e($href) ?>">
  <span class="blog-card__media<?= $cover === '' ? ' blog-card__media--empty' : '' ?>">
    <?php if ($cover !== ''): ?>
      <img src="<?= e($cover) ?>" alt="<?= e((string)($item['cover_alt'] ?? $title)) ?>"
           <?= $lazy ? 'loading="lazy" ' : '' ?>decoding="async">
    <?php endif; ?>
  </span>
  <span class="blog-card__body">
    <span class="blog-card__title"><?= e($title) ?></span>
    <?php
    $meta = [];
    if (!empty($item['date'])) {
        $meta[] = e((string)$item['date']);
    }
    if (!empty($item['author'])) {
        $meta[] = e((string)$item['author']);
    }
    ?>
    <?php if ($meta !== []): ?>
      <span class="blog-card__meta muted"><?= implode(' · ', $meta) ?></span>
    <?php endif; ?>
    <?php if (!empty($item['excerpt'])): ?>
      <span class="blog-card__excerpt"><?= e((string)$item['excerpt']) ?></span>
    <?php endif; ?>
    <?php if ($tags !== []): ?>
      <span class="blog-card__tags">
        <?php foreach ($tags as $tag): ?>
          <span class="blog-tag">#<?= e((string)($tag['name'] ?? '')) ?></span>
        <?php endforeach; ?>
      </span>
    <?php endif; ?>
  </span>
</a>
