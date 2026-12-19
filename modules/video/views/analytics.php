<?php declare(strict_types=1); ?>
<section class="video-analytics">
  <p class="muted"><?= te('video.analytics.lede') ?></p>
  <?php if (empty($biOn)): ?>
    <p class="video-warn"><?= te('video.analytics.need_bi') ?>
      — <a href="/video/presence"><?= te('video.menu.presence') ?></a>
    </p>
  <?php else: ?>
    <h2><?= te('video.recipe.absence_hours') ?></h2>
    <div class="video-bi-embed">
      <?php BiPanel::render('video_absence_hours', $params, ['permission' => 'video.view', 'wrap' => true]); ?>
    </div>
    <h2><?= te('video.recipe.ack_latency') ?></h2>
    <div class="video-bi-embed">
      <?php BiPanel::render('video_ack_latency', $params, ['permission' => 'video.view', 'wrap' => true]); ?>
    </div>
    <p><a href="/bi/run?family=video_absence_hours"><?= te('video.analytics.open_bi') ?></a></p>
  <?php endif; ?>
</section>
