<?php
declare(strict_types=1);
/**
 * @var string $consent_url @var string $handoff_url @var int $rate_per_minute
 * @var list<array{id:int,host:string,name:string,enabled:bool,configurator:bool}> $hosts
 * @var bool $sites_enabled @var bool $intake_enabled @var bool $link_available
 * @var array<string,int> $roles
 * @var string $message @var string $error
 */
?>
<section class="page-head"><p class="lede"><?= te('configurator.settings.lede') ?></p></section>
<?php if ($message !== '' && $error === ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php if (!$intake_enabled && $handoff_url === ''): ?><div class="flash flash-warn"><?= te('configurator.settings.no_intake') ?></div><?php endif; ?>
<?php if (!$link_available): ?><div class="flash flash-warn"><?= te('configurator.deal.link_unavailable') ?></div><?php endif; ?>

<div class="page-actions">
  <a class="btn-secondary" href="/configurator"><?= te('configurator.menu.preview') ?></a>
</div>

<h2><?= te('configurator.settings.hosts') ?></h2>
<?php if (!$sites_enabled): ?>
  <p class="muted"><?= te('configurator.settings.no_sites') ?></p>
<?php elseif ($hosts === []): ?>
  <p class="muted"><?= te('configurator.settings.no_hosts') ?></p>
<?php else: ?>
  <p class="muted"><?= te('configurator.settings.hosts_lede') ?></p>
  <ul>
    <?php foreach ($hosts as $h): ?>
      <li>
        <a href="/sites/hosts/<?= (int)$h['id'] ?>/edit"><?= e($h['host'] !== '' ? $h['host'] : $h['name']) ?></a>
        — <?= te($h['configurator'] ? 'configurator.settings.host_on' : 'configurator.settings.host_off') ?>
        <?php if ($h['configurator'] && $h['enabled'] && $h['host'] !== ''): ?>
          · <span class="muted">https://<?= e($h['host']) ?>/configurator</span>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
  <p class="muted"><?= te('configurator.settings.embed_hint') ?></p>
<?php endif; ?>

<h2><?= te('configurator.settings.catalog') ?></h2>
<p class="muted"><?= te('configurator.settings.catalog_lede', [
    'features' => (int)$roles['feature'],
    'options' => (int)$roles['option'],
    'integrations' => (int)$roles['integration'],
    'silent' => (int)$roles['part'] + (int)$roles['base'] + (int)$roles['system'],
]) ?></p>

<h2><?= te('configurator.settings.form') ?></h2>
<form method="post" class="form-grid" autocomplete="off">
  <label><?= te('configurator.settings.consent_url') ?>
    <input type="text" name="consent_url" value="<?= e($consent_url) ?>" placeholder="/privacy">
  </label>
  <p class="muted"><?= te('configurator.settings.consent_hint') ?></p>
  <label><?= te('configurator.settings.handoff_url') ?>
    <input type="text" name="handoff_url" value="<?= e($handoff_url) ?>" placeholder="https://integrator.example/configurator/">
  </label>
  <p class="muted"><?= te('configurator.settings.handoff_hint') ?></p>
  <label><?= te('configurator.settings.rate') ?>
    <input type="number" name="rate_per_minute" min="1" max="120" value="<?= (int)$rate_per_minute ?>">
  </label>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>
