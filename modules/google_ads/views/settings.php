<?php
declare(strict_types=1);
/** @var array $cfg */
/** @var string $snippet */
?>
<div class="page-head">
    <h1><?= te('google_ads.settings.title') ?></h1>
</div>

<form method="post" action="/google-ads/settings" class="card">
    <div class="form-group">
        <label><?= te('google_ads.settings.public_url') ?></label>
        <input type="url" name="public_url" value="<?= e((string)$cfg['public_url']) ?>" placeholder="https://admin.example.com">
    </div>
    <div class="form-group">
        <label><?= te('google_ads.settings.default_currency') ?></label>
        <input type="text" name="default_currency" maxlength="3" value="<?= e((string)$cfg['default_currency']) ?>">
    </div>
    <div class="form-group">
        <label><?= te('google_ads.settings.ingest_secret') ?> <?= $cfg['ingest_secret_set'] ? '(' . te('google_ads.ingest.secret_set') . ')' : '' ?></label>
        <input type="password" name="ingest_secret" value="" autocomplete="new-password" placeholder="<?= te('google_ads.settings.secret_keep') ?>">
    </div>
    <div class="form-group">
        <label><input type="checkbox" name="generate_secret" value="1"> <?= te('google_ads.settings.generate_secret') ?></label>
    </div>
    <div class="page-actions">
        <button class="btn btn-primary" type="submit"><?= te('google_ads.save') ?></button>
    </div>
</form>

<div class="card">
    <h2><?= te('google_ads.settings.snippet_title') ?></h2>
    <p class="muted"><?= te('google_ads.settings.snippet_hint') ?></p>
    <textarea readonly rows="30" style="width:100%;font-family:monospace" onclick="this.select()"><?= e($snippet) ?></textarea>
</div>
