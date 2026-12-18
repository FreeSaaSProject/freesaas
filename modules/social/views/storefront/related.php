<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var string $label */
if ($items === []) {
    return;
}
?>
<section class="blog-related">
  <h2 class="blog-related__title"><?= e($label) ?></h2>
  <div class="blog-grid blog-grid--related">
    <?php foreach ($items as $item): ?>
      <?= SocialBlogViews::partial('card', ['item' => $item]) ?>
    <?php endforeach; ?>
  </div>
</section>
