<?php
declare(strict_types=1);
/** @var array<string, mixed> $snapshot */
?>
<div class="page-head">
    <h1><?php te('sberzdorovye.title.settings'); ?></h1>
</div>

<form method="post" action="/sberzdorovye/settings" class="form">
    <h2><?php te('sberzdorovye.section.api'); ?></h2>
    <div class="form-row">
        <label for="sb_mode"><?php te('sberzdorovye.field.mode'); ?></label>
        <select id="sb_mode" name="mode">
            <option value="stub"<?= ($snapshot['mode'] ?? 'stub') === 'stub' ? ' selected' : '' ?>><?php te('sberzdorovye.mode.stub'); ?></option>
            <option value="live"<?= ($snapshot['mode'] ?? 'stub') === 'live' ? ' selected' : '' ?>><?php te('sberzdorovye.mode.live'); ?></option>
        </select>
    </div>

    <div class="form-row">
        <label for="sb_api_token"><?php te('sberzdorovye.field.api_token'); ?></label>
        <input id="sb_api_token" type="password" name="api_token" value="" autocomplete="new-password">
        <small class="muted"><?php te('sberzdorovye.field.token_hint'); ?></small>
    </div>

    <h2><?php te('sberzdorovye.section.clinic'); ?></h2>
    <div class="form-row">
        <label for="sb_clinic_ext"><?php te('sberzdorovye.field.clinic_external_id'); ?></label>
        <input id="sb_clinic_ext" type="text" name="clinic_external_id" value="<?= e((string)($snapshot['clinic_external_id'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="sb_clinic_name"><?php te('sberzdorovye.field.clinic_name'); ?></label>
        <input id="sb_clinic_name" type="text" name="clinic_name" value="<?= e((string)($snapshot['clinic_name'] ?? '')) ?>">
    </div>

    <h2><?php te('sberzdorovye.section.export'); ?></h2>
    <div class="form-row">
        <label for="sb_horizon"><?php te('sberzdorovye.field.horizon_days'); ?></label>
        <input id="sb_horizon" type="number" min="1" max="60" name="horizon_days" value="<?= (int)($snapshot['horizon_days'] ?? 14) ?>">
    </div>

    <div class="form-row">
        <label for="sb_step"><?php te('sberzdorovye.field.slot_step_min'); ?></label>
        <input id="sb_step" type="number" min="5" max="60" step="5" name="slot_step_min" value="<?= (int)($snapshot['slot_step_min'] ?? 30) ?>">
    </div>

    <div class="page-actions">
        <button type="submit" class="btn btn-primary"><?php te('sberzdorovye.btn.save'); ?></button>
    </div>
</form>
