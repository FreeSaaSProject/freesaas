<?php
declare(strict_types=1);
/** @var list<array{name:string,url:string,thumb:string}> $files */
?>
<div class="achats-files">
  <?php foreach ($files as $f): ?>
    <?php if ($f['url'] === ''): ?>
      <span><?= e($f['name']) ?> <small><?= te('assistant.chats.js.no_file') ?></small></span>
    <?php else: ?>
      <a href="<?= e($f['url']) ?>" title="<?= e($f['name']) ?>" target="_blank" rel="noopener" data-nav-no-ret><?php if ($f['thumb'] !== ''): ?><img src="<?= e($f['thumb']) ?>" alt="<?= e($f['name']) ?>" loading="lazy"><?php else: ?><?= e($f['name']) ?><?php endif; ?></a>
    <?php endif; ?>
  <?php endforeach; ?>
</div>
