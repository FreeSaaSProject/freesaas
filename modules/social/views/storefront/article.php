<?php
declare(strict_types=1);
/** @var string $title */
/** @var string $subtitle */
/** @var string $lead */
/** @var string $author */
/** @var string $date */
/** @var string $reading_label */
/** @var array<string,mixed> $cover */
/** @var list<array<string,mixed>> $figures */
/** @var list<array<string,mixed>> $tags */
/** @var list<array{id:string,label:string}> $toc */
/** @var string $toc_label */
/** @var string $toc_toggle_label */
/** @var string $body_html */
/** @var list<array<string,mixed>> $related */
/** @var string $related_label */
/** @var list<array<string,mixed>> $breadcrumbs */
$coverSrc = (string)($cover['src'] ?? '');
$hasToc = $toc !== [];
?>
<div class="page-shell blog-shell blog-article-shell">
  <div class="blog-progress" aria-hidden="true"><span class="blog-progress__bar"></span></div>
  <?= SocialBlogViews::partial('breadcrumbs', ['breadcrumbs' => $breadcrumbs]) ?>

  <div class="blog-article-layout<?= $hasToc ? ' blog-article-layout--toc' : '' ?>">
    <article class="blog-article">
      <header class="blog-article__header">
        <h1 class="blog-article__title"><?= e($title) ?></h1>
        <?php if ($subtitle !== ''): ?>
          <p class="blog-article__subtitle"><?= e($subtitle) ?></p>
        <?php endif; ?>
        <?php if ($lead !== ''): ?>
          <p class="article-lead blog-article__lead"><?= e($lead) ?></p>
        <?php endif; ?>
        <p class="blog-article__byline muted">
          <?php
          $bits = [];
          if ($date !== '') {
              $bits[] = '<span class="blog-article__date">' . e($date) . '</span>';
          }
          if ($author !== '') {
              $bits[] = '<span class="blog-article__author">' . e($author) . '</span>';
          }
          if ($reading_label !== '') {
              $bits[] = '<span class="blog-article__reading">' . e($reading_label) . '</span>';
          }
          echo implode(' · ', $bits);
          ?>
        </p>
        <?php if ($tags !== []): ?>
          <p class="blog-article__tags">
            <?php foreach ($tags as $tag): ?>
              <a class="blog-tag-chip" href="<?= e((string)($tag['href'] ?? '#')) ?>">#<?= e((string)($tag['name'] ?? '')) ?></a>
            <?php endforeach; ?>
          </p>
        <?php endif; ?>
      </header>

      <?php if ($coverSrc !== ''): ?>
        <figure class="blog-article__cover article-figure">
          <a class="blog-lightbox" href="<?= e((string)($cover['full_url'] ?? $coverSrc)) ?>">
            <img src="<?= e($coverSrc) ?>"
                 <?= ($cover['srcset'] ?? '') !== '' ? 'srcset="' . e((string)$cover['srcset']) . '"' : '' ?>
                 <?= ($cover['sizes'] ?? '') !== '' ? 'sizes="' . e((string)$cover['sizes']) . '"' : '' ?>
                 alt="<?= e((string)($cover['alt'] ?? $title)) ?>"
                 <?= !empty($cover['width']) ? 'width="' . (int)$cover['width'] . '"' : '' ?>
                 <?= !empty($cover['height']) ? 'height="' . (int)$cover['height'] . '"' : '' ?>
                 decoding="async">
          </a>
          <?php if (!empty($cover['caption'])): ?>
            <figcaption><?= e((string)$cover['caption']) ?></figcaption>
          <?php endif; ?>
        </figure>
      <?php endif; ?>

      <?php if ($hasToc): ?>
        <details class="blog-toc blog-toc--mobile">
          <summary><?= e($toc_toggle_label !== '' ? $toc_toggle_label : $toc_label) ?></summary>
          <?= SocialBlogViews::partial('toc', ['items' => $toc, 'label' => $toc_label, 'nav_only' => true]) ?>
        </details>
      <?php endif; ?>

      <div class="blog-prose prose">
        <?= $body_html ?>
      </div>

      <?php if ($figures !== []): ?>
        <div class="blog-figures">
          <?php foreach ($figures as $fig): ?>
            <figure class="article-figure<?= !empty($fig['wide']) ? ' article-figure-wide' : '' ?>">
              <a class="blog-lightbox" href="<?= e((string)($fig['full_url'] ?? $fig['src'] ?? '#')) ?>">
                <img src="<?= e((string)($fig['src'] ?? '')) ?>"
                     <?= ($fig['srcset'] ?? '') !== '' ? 'srcset="' . e((string)$fig['srcset']) . '"' : '' ?>
                     <?= ($fig['sizes'] ?? '') !== '' ? 'sizes="' . e((string)$fig['sizes']) . '"' : '' ?>
                     alt="<?= e((string)($fig['alt'] ?? '')) ?>"
                     loading="lazy" decoding="async">
              </a>
              <?php if (!empty($fig['caption'])): ?>
                <figcaption><?= e((string)$fig['caption']) ?></figcaption>
              <?php endif; ?>
            </figure>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </article>

    <?php if ($hasToc): ?>
      <aside class="blog-toc-rail" aria-label="<?= e($toc_label) ?>">
        <div class="blog-toc blog-toc--desktop">
          <p class="blog-toc__title"><?= e($toc_label) ?></p>
          <?= SocialBlogViews::partial('toc', ['items' => $toc, 'label' => $toc_label, 'nav_only' => true]) ?>
        </div>
      </aside>
    <?php endif; ?>
  </div>

  <?php if ($related !== []): ?>
    <?= SocialBlogViews::partial('related', ['items' => $related, 'label' => $related_label]) ?>
  <?php endif; ?>
</div>
