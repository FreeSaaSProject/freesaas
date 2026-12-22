<?php
declare(strict_types=1);
/** @var array<string,mixed> $preview */
/** @var int $expires_at */
// Standalone document for non-frame previews opened from a share link (no admin chrome, no session).
$css = '/modules/social/assets/css/social.css';
$warnings = (array)($preview['warnings'] ?? []);
$facts = (array)($preview['facts'] ?? []);
?>
<!doctype html>
<html lang="<?= e(I18n::locale()) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow,noarchive">
  <meta name="referrer" content="no-referrer">
  <title><?= e((string)($preview['title'] ?? t('social.preview.title'))) ?></title>
  <link rel="stylesheet" href="<?= e($css) ?>">
  <style>body{margin:0;padding:1.5rem;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#f4f6f8}.social-preview-public{max-width:560px;margin:0 auto}.social-preview-warn{background:#fff3cd;color:#7a5b00;border-radius:8px;padding:.5rem .75rem;margin:.35rem 0}</style>
</head>
<body>
<div class="social-preview-public">
  <h1><?= e((string)($preview['title'] ?? '')) ?></h1>
  <p class="muted"><?= te('social.preview.readonly_note') ?> · <?= te('social.preview.expires') ?>: <?= e(date('Y-m-d H:i', $expires_at)) ?></p>
  <?php foreach ($warnings as $w): ?>
    <p class="social-preview-warn"><?= e((string)$w) ?></p>
  <?php endforeach; ?>
  <?php if ($facts !== []): ?>
    <dl class="social-preview-facts">
      <?php foreach ($facts as $k => $v): ?>
        <dt><?= e((string)$k) ?></dt><dd><?= e((string)$v) ?></dd>
      <?php endforeach; ?>
    </dl>
  <?php endif; ?>
  <div class="social-preview-inline"><?= (string)($preview['html'] ?? '') ?></div>
</div>
</body>
</html>
