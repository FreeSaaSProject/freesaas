<?php
declare(strict_types=1);
/** @var array $cfg */
?>
<div class="page-head">
    <h1><?= te('yandex_maps.settings.title') ?></h1>
</div>

<form method="post" action="/yandex-maps/settings" class="card">
    <div class="form-group">
        <label><?= te('yandex_maps.settings.mode') ?></label>
        <select name="mode">
            <option value="stub" <?= $cfg['mode'] === 'stub' ? 'selected' : '' ?>><?= te('yandex_maps.settings.mode_stub') ?></option>
            <option value="live" <?= $cfg['mode'] === 'live' ? 'selected' : '' ?>><?= te('yandex_maps.settings.mode_live') ?></option>
        </select>
    </div>
    <div class="form-group">
        <label><?= te('yandex_maps.settings.storefront_url') ?></label>
        <input type="url" name="storefront_url" value="<?= e((string)$cfg['storefront_url']) ?>">
    </div>
    <div class="form-group">
        <label><?= te('yandex_maps.settings.feed_token') ?></label>
        <input type="text" name="feed_token" value="<?= e((string)$cfg['feed_token']) ?>">
    </div>
    <div class="form-group">
        <label><?= te('yandex_maps.settings.currency') ?></label>
        <input type="text" name="currency" value="<?= e((string)$cfg['currency']) ?>">
    </div>
    <div class="form-group">
        <label><?= te('yandex_maps.settings.api_base_url') ?></label>
        <input type="url" name="api_base_url" value="<?= e((string)$cfg['api_base_url']) ?>">
    </div>
    <div class="form-group">
        <label><?= te('yandex_maps.settings.oauth_token') ?> <?= $cfg['oauth_token_set'] ? '(set)' : '' ?></label>
        <input type="password" name="oauth_token" value="" autocomplete="new-password">
    </div>
    <div class="form-group">
        <label><?= te('yandex_maps.settings.webhook_secret') ?> <?= $cfg['webhook_secret_set'] ? '(set)' : '' ?></label>
        <input type="password" name="webhook_secret" value="" autocomplete="new-password">
    </div>
    <div class="form-group">
        <label><?= te('yandex_maps.settings.horizon_days') ?></label>
        <input type="number" name="horizon_days" min="1" max="60" value="<?= (int)$cfg['horizon_days'] ?>">
    </div>
    <div class="form-group">
        <label><input type="checkbox" name="cron_enabled" value="1" <?= !empty($cfg['cron_enabled']) ? 'checked' : '' ?>> <?= te('yandex_maps.settings.cron_enabled') ?></label>
    </div>
    <div class="page-actions">
        <button class="btn btn-primary" type="submit"><?= te('yandex_maps.status.save_service') ?></button>
    </div>
</form>
