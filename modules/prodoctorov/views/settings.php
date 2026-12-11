<?php
declare(strict_types=1);
/** @var array<string, mixed> $snapshot */
/** @var string $widgetHtml */
?>
<div class="page-head">
    <h1><?php te('prodoctorov.title.settings'); ?></h1>
</div>

<form method="post" action="/prodoctorov/settings" class="form">
    <h2><?php te('prodoctorov.section.api'); ?></h2>
    <div class="form-row">
        <label for="pd_mode"><?php te('prodoctorov.field.mode'); ?></label>
        <select id="pd_mode" name="mode">
            <option value="stub"<?= ($snapshot['mode'] ?? 'stub') === 'stub' ? ' selected' : '' ?>><?php te('prodoctorov.mode.stub'); ?></option>
            <option value="live"<?= ($snapshot['mode'] ?? 'stub') === 'live' ? ' selected' : '' ?>><?php te('prodoctorov.mode.live'); ?></option>
        </select>
    </div>

    <div class="form-row">
        <label for="pd_api_base_url"><?php te('prodoctorov.field.api_base_url'); ?></label>
        <input id="pd_api_base_url" type="url" name="api_base_url" value="<?= e((string)($snapshot['api_base_url'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="pd_mis_token"><?php te('prodoctorov.field.mis_token'); ?></label>
        <input id="pd_mis_token" type="password" name="mis_token" value="" autocomplete="new-password">
        <small class="muted"><?php te('prodoctorov.field.token_hint'); ?></small>
    </div>

    <div class="form-row">
        <label for="pd_clinic_token"><?php te('prodoctorov.field.clinic_token'); ?></label>
        <input id="pd_clinic_token" type="password" name="clinic_token" value="" autocomplete="new-password">
        <small class="muted"><?php te('prodoctorov.field.token_hint'); ?></small>
    </div>

    <div class="form-row">
        <label for="pd_webhook_secret"><?php te('prodoctorov.field.webhook_secret'); ?></label>
        <input id="pd_webhook_secret" type="password" name="webhook_secret" value="" autocomplete="new-password">
        <small class="muted"><?php te('prodoctorov.field.token_hint'); ?></small>
    </div>

    <h2><?php te('prodoctorov.section.widget'); ?></h2>
    <div class="form-row">
        <label for="pd_clinic_ext"><?php te('prodoctorov.field.clinic_external_id'); ?></label>
        <input id="pd_clinic_ext" type="text" name="clinic_external_id" value="<?= e((string)($snapshot['clinic_external_id'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="pd_clinic_url"><?php te('prodoctorov.field.clinic_profile_url'); ?></label>
        <input id="pd_clinic_url" type="url" name="clinic_profile_url" value="<?= e((string)($snapshot['clinic_profile_url'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="pd_widget_html"><?php te('prodoctorov.field.clinic_widget_html'); ?></label>
        <textarea id="pd_widget_html" name="clinic_widget_html" rows="5"><?= e($widgetHtml) ?></textarea>
    </div>

    <h2><?php te('prodoctorov.section.export'); ?></h2>
    <div class="form-row">
        <label for="pd_horizon"><?php te('prodoctorov.field.horizon_days'); ?></label>
        <input id="pd_horizon" type="number" min="1" max="60" name="horizon_days" value="<?= (int)($snapshot['horizon_days'] ?? 14) ?>">
    </div>

    <div class="form-row">
        <label for="pd_step"><?php te('prodoctorov.field.slot_step_min'); ?></label>
        <input id="pd_step" type="number" min="5" max="60" step="5" name="slot_step_min" value="<?= (int)($snapshot['slot_step_min'] ?? 15) ?>">
    </div>

    <div class="form-row">
        <label>
            <input type="checkbox" name="cron_enabled" value="1"<?= !empty($snapshot['cron_enabled']) ? ' checked' : '' ?>>
            <?php te('prodoctorov.field.cron_enabled'); ?>
        </label>
    </div>

    <div class="page-actions">
        <button type="submit" class="btn btn-primary"><?php te('prodoctorov.btn.save'); ?></button>
    </div>
</form>
