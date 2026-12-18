<?php
declare(strict_types=1);
/** @var string $title */
/** @var string $all_href */
/** @var string $all_label */
/** @var list<array<string,mixed>> $items */
if ($items === []) {
    return;
}
?>
<section class="blog-latest scene" id="blog">
  <div class="wrap">
    <div class="scene-head blog-latest__head">
      <h2 class="blog-latest__title"><?= e($title) ?></h2>
      <p><a class="blog-latest__all" href="<?= e($all_href) ?>"><?= e($all_label) ?></a></p>
    </div>
    <div class="blog-grid blog-grid--latest">
      <?php foreach ($items as $item): ?>
        <?= SocialBlogViews::partial('card', ['item' => $item]) ?>
      <?php endforeach; ?>
    </div>
  </div>
</section>
