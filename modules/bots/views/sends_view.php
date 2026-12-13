<?php
declare(strict_types=1);
/** @var array<string,mixed> $row */
/** @var array{kind:string,id:int,label:string,href:string,html:string} $recipient */
/** @var string $statusLabel */
/** @var string $error */
/** @var string $body */
/** @var array<string,mixed>|null $markup */
/** @var list<string> $images */
$src = (int)($row['BOT_SOURCE'] ?? 1);
$aud = $src === 2 ? t('bots.settings.audience.staff') : t('bots.settings.audience.client');
$dtsend = (int)($row['DTSEND'] ?? 0);
?>
<section class="page-head">
  <p class="lede"><?= te('bots.sends.view_lede') ?></p>
  <p class="page-actions">
    <a class="btn-secondary" href="/bots/sends"><?= te('bots.menu.sends') ?></a>
  </p>
</section>

<dl class="bots-send-meta">
  <dt><?= te('bots.sends.col.id') ?></dt>
  <dd><?= (int)$row['ID'] ?></dd>
  <dt><?= te('bots.sends.col.user') ?></dt>
  <dd><?= $recipient['html'] ?></dd>
  <dt><?= te('bots.sends.col.audience') ?></dt>
  <dd><?= e($aud) ?></dd>
  <dt><?= te('bots.sends.col.status') ?></dt>
  <dd class="bots-sends-status">
    <span><?= e($statusLabel) ?></span>
    <?php if ($error !== ''): ?>
      <span class="bots-sends-error"><?= e($error) ?></span>
    <?php endif; ?>
  </dd>
  <dt><?= te('bots.sends.col.name') ?></dt>
  <dd><?= e((string)($row['NAME'] ?? '')) !== '' ? e((string)$row['NAME']) : '—' ?></dd>
  <dt><?= te('bots.sends.col.dtsend') ?></dt>
  <dd><?= $dtsend > 0 ? e(I18n::formatDate($dtsend, 'datetime')) : '—' ?></dd>
</dl>

<h2><?= te('bots.sends.col.text') ?></h2>
<pre class="bots-send-body"><?= $body !== '' ? e($body) : '—' ?></pre>
<?php if (is_array($markup) && $markup !== []): ?>
  <p class="muted"><?= te('bots.sends.has_buttons') ?></p>
<?php endif; ?>
<?php if ($images !== []): ?>
  <p class="muted"><?= e(t('bots.sends.has_images', ['n' => (string)count($images)])) ?></p>
<?php endif; ?>
