<?php declare(strict_types=1); ?>
<section class="video-kiosk" data-video-kiosk>
  <h1><?= e((string)$card['NAME']) ?></h1>
  <p class="video-kiosk-state">
    <span class="video-badge video-zone-<?= e((string)($card['ZONE_STATE'] ?? 'present')) ?>">
      <?= te('video.zone.state.' . (string)($card['ZONE_STATE'] ?? 'present')) ?>
    </span>
  </p>

  <?php if ($open !== []): ?>
    <div class="video-kiosk-alerts" data-sound="1">
      <h2><?= te('video.kiosk.open_alerts') ?></h2>
      <?php foreach ($open as $a): ?>
        <article class="video-kiosk-alert">
          <p><strong><?= e((string)$a['KIND']) ?></strong> · L<?= (int)($a['LEVEL'] ?? 0) ?></p>
          <p><?= e((string)$a['MESSAGE']) ?></p>
          <p class="muted"><?= e(date('H:i:s', (int)$a['DT'])) ?></p>
          <?php if ((int)($a['LEVEL'] ?? 0) >= 1): ?>
            <form method="post" class="form">
              <input type="hidden" name="action" value="ack">
              <input type="hidden" name="alert_id" value="<?= (int)$a['ID'] ?>">
              <button type="submit" name="outcome" value="accepted" class="btn-primary"><?= te('video.ack.accepted') ?></button>
              <button type="submit" name="outcome" value="false_alarm" class="btn-ghost"><?= te('video.ack.false_alarm') ?></button>
            </form>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
    <audio id="video-kiosk-beep" preload="auto">
      <source src="data:audio/wav;base64,UklGRiQAAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YQAAAAA=" type="audio/wav">
    </audio>
    <script>
    (function () {
      var a = document.getElementById('video-kiosk-beep');
      if (a) { try { a.play(); } catch (e) {} }
      setTimeout(function () { location.reload(); }, 15000);
    })();
    </script>
  <?php else: ?>
    <p class="video-ok"><?= te('video.kiosk.all_clear') ?></p>
    <script>setTimeout(function () { location.reload(); }, 20000);</script>
  <?php endif; ?>

  <p><a href="/video/posts/<?= (int)$postId ?>"><?= te('video.posts.open') ?></a></p>
</section>
