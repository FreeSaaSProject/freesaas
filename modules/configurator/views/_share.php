<?php
declare(strict_types=1);
/**
 * Personal link of a deal plus messenger / mail actions for its contacts.
 *
 * @var string $link
 * @var list<array{name:string,actions:list<array{kind:string,label:string,href:string}>}> $share
 */
$link = (string)($link ?? '');
$share = is_array($share ?? null) ? $share : [];
?>
<?php if ($link === ''): ?>
  <p class="muted"><?= te('configurator.deal.link_unavailable') ?></p>
<?php else: ?>
  <p class="muted"><?= te('configurator.panel.link_lede') ?></p>
  <p><input class="crm-copy-url cfgr-link-input" readonly value="<?= e($link) ?>" onclick="this.select()" aria-label="<?= te('configurator.deal.link') ?>"></p>
  <?php if ($share !== []): ?>
    <div class="cfgr-share">
      <?php foreach ($share as $who): ?>
        <p class="cfgr-share-row">
          <span class="cfgr-share-name"><?= e((string)$who['name']) ?></span>
          <?php foreach ($who['actions'] as $act): ?>
            <a class="btn-sm" href="<?= e((string)$act['href']) ?>"<?= ($act['kind'] ?? '') === 'mail' ? '' : ' target="_blank" rel="noopener noreferrer"' ?>><?= e((string)$act['label']) ?></a>
          <?php endforeach; ?>
        </p>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <p class="muted"><?= te('configurator.panel.share_none') ?></p>
  <?php endif; ?>
<?php endif; ?>
