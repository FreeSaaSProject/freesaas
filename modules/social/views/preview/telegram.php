<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $steps */
/** @var list<array{id:int,url:string}> $images */
/** @var string $video_name */
/** @var string $channel_name */
// Trusted fragment: every dynamic value is escaped; message HTML comes from SocialTelegramHtml (allow-listed tags).
?>
<div class="tgp">
  <div class="tgp-head"><?= e($channel_name) ?></div>
  <?php foreach ($steps as $st): ?>
    <div class="tgp-msg">
      <?php if ($st['type'] === 'photo' || $st['type'] === 'album'): ?>
        <div class="tgp-media tgp-media-<?= (int)min(4, max(1, (int)$st['count'])) ?>">
          <?php foreach (array_slice($images, 0, (int)$st['count']) as $img): ?>
            <?php if ($img['url'] !== ''): ?>
              <img src="<?= e($img['url']) ?>" alt="" loading="lazy">
            <?php else: ?>
              <span class="tgp-ph">#<?= (int)$img['id'] ?></span>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
      <?php elseif ($st['type'] === 'video'): ?>
        <div class="tgp-media tgp-media-1"><span class="tgp-ph">▶ <?= e($video_name) ?></span></div>
      <?php endif; ?>
      <?php if ((string)$st['html'] !== ''): ?>
        <div class="tgp-text"><?= (string)$st['html'] ?></div>
      <?php endif; ?>
      <div class="tgp-kind"><?= te('social.preview.tg.step.' . ($st['type'] === 'message' ? 'message' : ($st['caption'] ? $st['type'] . '_caption' : $st['type']))) ?></div>
    </div>
  <?php endforeach; ?>
  <?php if ($steps === []): ?>
    <p class="muted"><?= te('social.preview.tg.empty') ?></p>
  <?php endif; ?>
</div>
