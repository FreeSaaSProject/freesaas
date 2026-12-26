<?php
declare(strict_types=1);
/** @var string $worker @var array<string,string>|null $sites null = the worker did not answer @var string $yandex_folder @var bool $yandex_key_set @var bool $brave_key_set */
/** @var string $message @var string $error @var array<string,mixed>|null $test */
$saved = static fn (bool $on): string => $on ? t('websearch.settings.key_set') : '';
?>
<section class="page-head"><p class="lede"><?= te('websearch.settings.lede') ?></p></section>
<?php if ($message !== '' && $error === ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php if ($worker === ''): ?>
  <div class="flash flash-warn"><?= te('websearch.err.no_host') ?> <a href="/edge-hosts"><?= te('websearch.settings.hosts') ?></a></div>
<?php else: ?>
  <p class="muted"><?= te('websearch.settings.worker', ['name' => $worker]) ?></p>
  <?php if ($sites === null): ?><div class="flash flash-warn"><?= te('websearch.settings.offline') ?> <a href="/edge-hosts"><?= te('websearch.settings.hosts') ?></a></div><?php else: ?>
  <p class="muted"><?= $sites !== [] ? te('websearch.settings.sites', ['names' => implode(', ', array_map(static fn (string $k, string $v): string => $k . ' (' . $v . ')', array_keys($sites), $sites))]) : te('websearch.settings.no_sites') ?></p>
  <?php endif; ?>
<?php endif; ?>

<?php if ($test !== null): ?>
  <h2><?= te('websearch.settings.test_result', ['provider' => (string)$test['provider']]) ?></h2>
  <?php foreach ($test['provider_errors'] as $name => $code): ?>
    <div class="flash flash-warn"><?= e((string)$name) ?>: <?= e(WebSearch::reason((string)$code)) ?></div>
  <?php endforeach; ?>
  <ul><?php foreach ($test['results'] as $r): ?><li><a href="<?= e((string)$r['url']) ?>" target="_blank" rel="noopener noreferrer"><?= e((string)$r['title']) ?></a></li><?php endforeach; ?></ul>
<?php endif; ?>

<form method="post" class="form-grid" autocomplete="off">
  <fieldset>
    <legend>Yandex Search API</legend>
    <p class="muted"><?= te('websearch.settings.yandex_hint') ?></p>
    <label><?= te('websearch.settings.folder') ?><input type="text" name="yandex_folder" value="<?= e($yandex_folder) ?>"></label>
    <label><?= te('websearch.settings.key') ?><input type="password" name="yandex_key" autocomplete="new-password" placeholder="<?= e($saved($yandex_key_set)) ?>"></label>
    <?php if ($yandex_key_set): ?><label class="check"><input type="checkbox" name="clear_yandex" value="1"> <?= te('websearch.settings.clear') ?></label><?php endif; ?>
  </fieldset>
  <fieldset>
    <legend>Brave Search API</legend>
    <p class="muted"><?= te('websearch.settings.brave_hint') ?></p>
    <label><?= te('websearch.settings.key') ?><input type="password" name="brave_key" autocomplete="new-password" placeholder="<?= e($saved($brave_key_set)) ?>"></label>
    <?php if ($brave_key_set): ?><label class="check"><input type="checkbox" name="clear_brave" value="1"> <?= te('websearch.settings.clear') ?></label><?php endif; ?>
  </fieldset>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <button class="btn-secondary" type="submit" name="test" value="1"><?= te('websearch.settings.save_test') ?></button>
  </div>
</form>
