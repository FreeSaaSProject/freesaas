<?php
declare(strict_types=1);
/** @var array{limit_pct:float,load_cap_pct:float,hours_per_shift:float,profile:string} $values */
/** @var string $error */
/** @var array{type:string,message:string}|null $flash */
?>
<?php if (is_array($flash)): ?>
<p class="flash flash-<?= e((string)$flash['type']) ?>"><?= e((string)$flash['message']) ?></p>
<?php endif; ?>
<?php if ($error !== ''): ?>
<p class="flash flash-error"><?= e($error) ?></p>
<?php endif; ?>
<form method="post" action="/planner/settings" class="stack">
    <input type="hidden" name="action" value="save">
    <label><?= te('planner.settings.limit') ?>
        <input type="number" name="limit_pct" min="5" max="90" step="1" value="<?= e((string)$values['limit_pct']) ?>">
    </label>
    <label><?= te('planner.settings.cap') ?>
        <input type="number" name="load_cap_pct" min="10" max="100" step="1" value="<?= e((string)$values['load_cap_pct']) ?>">
    </label>
    <label><?= te('planner.settings.hours') ?>
        <input type="number" name="hours_per_shift" min="1" max="24" step="0.5" value="<?= e((string)$values['hours_per_shift']) ?>">
    </label>
    <label><?= te('planner.settings.profile') ?>
        <select name="profile">
            <option value="services"<?= $values['profile'] === 'services' ? ' selected' : '' ?>><?= te('planner.profile.services') ?></option>
            <option value="generic"<?= $values['profile'] === 'generic' ? ' selected' : '' ?>><?= te('planner.profile.generic') ?></option>
        </select>
    </label>
    <div class="page-actions">
        <button type="submit" class="btn"><?= te('planner.save') ?></button>
    </div>
</form>
