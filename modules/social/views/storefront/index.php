<?php
declare(strict_types=1);
/** @var string $title */
/** @var string $lede */
/** @var array<string,mixed>|null $featured */
/** @var list<array<string,mixed>> $cards */
/** @var list<array<string,mixed>> $tags */
/** @var string $all_topics_href */
/** @var string $all_topics_label */
/** @var string $all_articles_href */
/** @var string $all_articles_label */
/** @var bool $is_tag */
/** @var string $empty_label */
/** @var array<string,mixed>|null $pager */
/** @var list<array<string,mixed>> $breadcrumbs */
?>
<div class="page-shell blog-shell">
  <?= SocialBlogViews::partial('breadcrumbs', ['breadcrumbs' => $breadcrumbs]) ?>
  <header class="blog-hero">
    <h1 class="blog-hero__title"><?= e($title) ?></h1>
    <?php if ($lede !== ''): ?>
      <p class="blog-hero__lede"><?= e($lede) ?></p>
    <?php endif; ?>
    <?php if (!empty($is_tag)): ?>
      <p class="blog-hero__back"><a href="<?= e($all_articles_href) ?>"><?= e($all_articles_label) ?></a></p>
    <?php endif; ?>
  </header>

  <?= SocialBlogViews::partial('tag_nav', [
      'tags' => $tags,
      'all_href' => $all_topics_href,
      'all_label' => $all_topics_label,
      'show_all' => empty($is_tag),
  ]) ?>

  <?php if ($featured !== null): ?>
    <?= SocialBlogViews::partial('featured', ['item' => $featured]) ?>
  <?php endif; ?>

  <?php if ($cards === [] && $featured === null): ?>
    <p class="blog-empty muted"><?= e($empty_label) ?></p>
  <?php elseif ($cards !== []): ?>
    <div class="blog-grid">
      <?php foreach ($cards as $item): ?>
        <?= SocialBlogViews::partial('card', ['item' => $item]) ?>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if (is_array($pager)): ?>
    <nav class="blog-pager" aria-label="pagination">
      <ul>
        <?php if (($pager['prev_href'] ?? '') !== ''): ?>
          <li><a href="<?= e((string)$pager['prev_href']) ?>"><?= e((string)$pager['prev_label']) ?></a></li>
        <?php endif; ?>
        <li class="blog-pager__status muted"><?= e((string)($pager['status'] ?? '')) ?></li>
        <?php if (($pager['next_href'] ?? '') !== ''): ?>
          <li><a href="<?= e((string)$pager['next_href']) ?>"><?= e((string)$pager['next_label']) ?></a></li>
        <?php endif; ?>
      </ul>
    </nav>
  <?php endif; ?>
</div>
