<?php
declare(strict_types=1);
/** @var list<array{title:string,url:string,module:string}> $tiles */
?>
<section class="page-head">
  <p class="lede"><?= t('crm.cc.lede') ?></p>
</section>
<?php if ($tiles === []): ?>
  <p class="muted"><?= te('crm.cc.empty') ?></p>
<?php else: ?>
<div class="crm-cc-tiles">
  <?php foreach ($tiles as $tile): ?>
    <a class="crm-panel crm-cc-tile" href="<?= e($tile['url']) ?>">
      <strong><?= e($tile['title']) ?></strong>
      <?php if ($tile['module'] !== ''): ?><span class="muted"><?= e($tile['module']) ?></span><?php endif; ?>
    </a>
  <?php endforeach; ?>
</div>
<?php endif; ?>
