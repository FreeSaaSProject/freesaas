<?php
declare(strict_types=1);
/** @var int $post_id */
/** @var array<string,mixed>|null $row */
/** @var array<string,mixed>|null $preview */
/** @var string $error */
/** @var bool $unsaved */
/** @var array<string,mixed> $posted */
/** @var list<array<string,mixed>> $channels */

$curChannel = (int)($preview['channel']['id'] ?? 0);
$editHref = $post_id > 0 ? '/social/posts/' . $post_id . '/edit' : '/social/posts/new';
?>
<div class="social-preview">
  <div class="social-preview-bar">
    <?php if ($unsaved): ?>
      <span class="social-badge social-badge-warn"><?= te('social.preview.unsaved') ?></span>
    <?php else: ?>
      <span class="social-badge"><?= te('social.preview.saved') ?></span>
    <?php endif; ?>
    <span class="muted"><?= te('social.preview.readonly_note') ?></span>
    <?php if ($channels !== []): ?>
      <form method="<?= $unsaved ? 'post' : 'get' ?>" class="inline-form social-preview-channel">
        <?php if ($unsaved): ?>
          <?php foreach ($posted as $k => $v): ?>
            <?php if ($k === 'channel_id'): continue; endif; ?>
            <?php foreach ((array)$v as $vv): ?>
              <?php if (is_scalar($vv)): ?>
                <input type="hidden" name="<?= e((string)$k) ?><?= is_array($v) ? '[]' : '' ?>" value="<?= e((string)$vv) ?>">
              <?php endif; ?>
            <?php endforeach; ?>
          <?php endforeach; ?>
        <?php endif; ?>
        <label><?= te('social.preview.channel') ?>
          <select name="channel_id" onchange="this.form.submit()">
            <?php foreach ($channels as $c): ?>
              <option value="<?= (int)$c['id'] ?>"<?= $curChannel === (int)$c['id'] ? ' selected' : '' ?>><?= e((string)$c['name']) ?> (<?= e((string)$c['driver']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit" class="btn-secondary"><?= te('social.preview.show') ?></button></noscript>
      </form>
    <?php endif; ?>
  </div>

  <?php if ($error !== ''): ?>
    <p class="flash flash-error"><?= e($error) ?></p>
  <?php endif; ?>

  <?php foreach ((array)($preview['warnings'] ?? []) as $w): ?>
    <p class="flash flash-warn social-preview-warn"><?= e((string)$w) ?></p>
  <?php endforeach; ?>

  <?php if ($preview !== null && !empty($preview['supported'])): ?>
    <h2><?= e((string)$preview['title']) ?>
      <small class="muted"><?= e((string)($preview['channel']['name'] ?? '')) ?></small>
    </h2>
    <?php if (!empty($preview['facts'])): ?>
      <dl class="social-preview-facts">
        <?php foreach ((array)$preview['facts'] as $k => $v): ?>
          <dt><?= e((string)$k) ?></dt><dd><?= e((string)$v) ?></dd>
        <?php endforeach; ?>
      </dl>
    <?php endif; ?>

    <?php if (($preview['mode'] ?? '') === 'frame'): ?>
      <div class="social-preview-devices">
        <input type="radio" name="dev" id="dev-d" checked><label for="dev-d"><?= te('social.preview.desktop') ?></label>
        <input type="radio" name="dev" id="dev-m"><label for="dev-m"><?= te('social.preview.mobile') ?></label>
        <div class="social-preview-stage">
          <iframe class="social-preview-frame" title="<?= te('social.preview.title') ?>" sandbox="allow-same-origin" referrerpolicy="no-referrer" loading="lazy" srcdoc="<?= e((string)$preview['html']) ?>"></iframe>
        </div>
      </div>
    <?php else: ?>
      <div class="social-preview-inline"><?= (string)$preview['html'] ?></div>
    <?php endif; ?>
  <?php endif; ?>

  <div class="page-actions">
    <a class="btn-secondary" href="<?= e($editHref) ?>"><?= te('social.preview.back_edit') ?></a>
    <?php if ($post_id > 0): ?>
      <a class="btn-secondary" href="/social/posts/<?= (int)$post_id ?>"><?= te('social.preview.back_view') ?></a>
    <?php endif; ?>
  </div>
</div>
