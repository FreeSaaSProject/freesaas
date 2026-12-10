<?php
declare(strict_types=1);
/** @var bool $isEdit */
/** @var array<string,mixed>|null $project */
/** @var list<array<string,mixed>> $staff */
/** @var string $error */
/** @var bool $canArchive */

$p = $project ?? [];
$aliasesStr = implode(', ', is_array($p['aliases'] ?? null) ? $p['aliases'] : []);
?>
<section class="page-head">
    <h1><?= $isEdit ? te('projects.title.edit') : te('projects.title.new') ?></h1>
</section>

<?php if ($error !== ''): ?>
    <div class="flash flash-error"><?= e($error) ?></div>
<?php endif; ?>

<form class="form" method="post" action="<?= $isEdit ? '/projects/' . (int)$p['ID'] . '/edit' : '/projects/new' ?>">
    <?= Csrf::field() ?>
    <div class="form-row">
        <label><?= te('projects.field.name') ?> *</label>
        <input type="text" name="name" required value="<?= e((string)($p['NAME'] ?? '')) ?>">
    </div>
    <div class="form-row">
        <label><?= te('projects.field.code') ?></label>
        <input type="text" name="code" value="<?= e((string)($p['CODE'] ?? '')) ?>">
        <div class="muted"><?= te('projects.field.code_hint') ?></div>
    </div>
    <div class="form-row">
        <label><?= te('projects.field.aliases') ?></label>
        <input type="text" name="aliases" value="<?= e($aliasesStr) ?>">
        <div class="muted"><?= te('projects.field.aliases_hint') ?></div>
    </div>
    <div class="form-row">
        <label><?= te('projects.field.status') ?></label>
        <select name="status">
            <?php $curSt = (string)($p['STATUS'] ?? 'active'); ?>
            <?php foreach (ProjectsRepository::STATUSES as $st): ?>
                <option value="<?= e($st) ?>" <?= $curSt === $st ? 'selected' : '' ?>><?= te('projects.status.' . $st) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-row">
        <label><?= te('projects.field.manager') ?></label>
        <select name="manager_user_id">
            <option value="0"><?= te('projects.none') ?></option>
            <?php $curMgr = (int)($p['MANAGER_USER_ID'] ?? 0); ?>
            <?php foreach ($staff as $u): ?>
                <?php $sid = (int)($u['id'] ?? 0); $sname = (string)($u['name'] ?? $u['login'] ?? ('#' . $sid)); ?>
                <option value="<?= $sid ?>" <?= $curMgr === $sid ? 'selected' : '' ?>><?= e($sname) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-row">
        <label><?= te('projects.field.start_date') ?></label>
        <input type="date" name="start_date" value="<?= e((string)($p['START_DATE'] ?? '')) ?>">
    </div>
    <div class="form-row">
        <label><?= te('projects.field.planned_end_date') ?></label>
        <input type="date" name="planned_end_date" value="<?= e((string)($p['PLANNED_END_DATE'] ?? '')) ?>">
    </div>
    <div class="form-row">
        <label><?= te('projects.field.actual_end_date') ?></label>
        <input type="date" name="actual_end_date" value="<?= e((string)($p['ACTUAL_END_DATE'] ?? '')) ?>">
    </div>
    <div class="form-row">
        <label><?= te('projects.field.description') ?></label>
        <textarea name="description" rows="4"><?= e((string)($p['DESCRIPTION'] ?? '')) ?></textarea>
    </div>
    <div class="page-actions">
        <button class="btn-primary" type="submit"><?= te('projects.action.save') ?></button>
    </div>
</form>

<?php if ($canArchive): ?>
    <form method="post" action="/projects/<?= (int)$p['ID'] ?>/edit" style="margin-top:16px" onsubmit="return confirm(<?= tj('projects.confirm.archive') ?>)">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="archive">
        <button class="btn-danger" type="submit"><?= te('projects.action.archive') ?></button>
    </form>
<?php endif; ?>
