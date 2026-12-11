<?php
declare(strict_types=1);
/** @var array<string, mixed> $snapshot */
?>
<div class="page-head">
    <h1><?php te('napopravku.title.settings'); ?></h1>
</div>

<form method="post" action="/napopravku/settings" class="form">
    <h2><?php te('napopravku.section.api'); ?></h2>
    <div class="form-row">
        <label for="np_mode"><?php te('napopravku.field.mode'); ?></label>
        <select id="np_mode" name="mode">
            <option value="stub"<?= ($snapshot['mode'] ?? 'stub') === 'stub' ? ' selected' : '' ?>><?php te('napopravku.mode.stub'); ?></option>
            <option value="live"<?= ($snapshot['mode'] ?? 'stub') === 'live' ? ' selected' : '' ?>><?php te('napopravku.mode.live'); ?></option>
        </select>
    </div>

    <div class="form-row">
        <label for="np_api_base_url"><?php te('napopravku.field.api_base_url'); ?></label>
        <input id="np_api_base_url" type="url" name="api_base_url" value="<?= e((string)($snapshot['api_base_url'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="np_api_token"><?php te('napopravku.field.api_token'); ?></label>
        <input id="np_api_token" type="password" name="api_token" value="" autocomplete="new-password">
        <small class="muted"><?php te('napopravku.field.token_hint'); ?></small>
    </div>

    <h2><?php te('napopravku.section.clinic'); ?></h2>
    <div class="form-row">
        <label for="np_clinic_ext"><?php te('napopravku.field.clinic_external_id'); ?></label>
        <input id="np_clinic_ext" type="text" name="clinic_external_id" value="<?= e((string)($snapshot['clinic_external_id'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="np_clinic_name"><?php te('napopravku.field.clinic_name'); ?></label>
        <input id="np_clinic_name" type="text" name="clinic_name" value="<?= e((string)($snapshot['clinic_name'] ?? '')) ?>">
    </div>

    <h2><?php te('napopravku.section.export'); ?></h2>
    <div class="form-row">
        <label for="np_horizon"><?php te('napopravku.field.horizon_days'); ?></label>
        <input id="np_horizon" type="number" min="1" max="60" name="horizon_days" value="<?= (int)($snapshot['horizon_days'] ?? 30) ?>">
    </div>

    <div class="form-row">
        <label for="np_step"><?php te('napopravku.field.slot_step_min'); ?></label>
        <input id="np_step" type="number" min="5" max="60" step="5" name="slot_step_min" value="<?= (int)($snapshot['slot_step_min'] ?? 30) ?>">
    </div>

    <div class="form-row">
        <label>
            <input type="checkbox" name="cron_enabled" value="1"<?= !empty($snapshot['cron_enabled']) ? ' checked' : '' ?>>
            <?php te('napopravku.field.cron_enabled'); ?>
        </label>
    </div>

    <div class="page-actions">
        <button type="submit" class="btn btn-primary"><?php te('napopravku.btn.save'); ?></button>
    </div>
</form>
