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

<form class="form-grid form-wide" method="post" action="<?= $isEdit ? '/projects/' . (int)$p['ID'] . '/edit' : '/projects/new' ?>">
    <?= Csrf::field() ?>
    <label><?= te('projects.field.name') ?> *
        <input type="text" name="name" required value="<?= e((string)($p['NAME'] ?? '')) ?>">
    </label>
    <?php $personal = $isEdit && ProjectsRepository::isPersonal($p); ?>
    <?php if (!$isEdit): ?>
        <label class="check"><input type="checkbox" name="personal" value="1"> <?= te('projects.field.personal') ?></label>
        <p class="form-hint"><?= te('projects.field.personal_hint') ?></p>
    <?php endif; ?>
    <?php if (!$personal): ?>
    <label><?= te('projects.field.code') ?>
        <input type="text" name="code" value="<?= e((string)($p['CODE'] ?? '')) ?>">
    </label>
    <p class="form-hint"><?= te('projects.field.code_hint') ?></p>
    <label><?= te('projects.field.aliases') ?>
        <input type="text" name="aliases" value="<?= e($aliasesStr) ?>">
    </label>
    <p class="form-hint"><?= te('projects.field.aliases_hint') ?></p>
    <?php endif; ?>
    <label><?= te('projects.field.status') ?>
        <select name="status">
            <?php $curSt = (string)($p['STATUS'] ?? 'active'); ?>
            <?php foreach (ProjectsRepository::STATUSES as $st): ?>
                <option value="<?= e($st) ?>" <?= $curSt === $st ? 'selected' : '' ?>><?= te('projects.status.' . $st) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php if (!$personal): ?>
    <label><?= te('projects.field.manager') ?>
        <select name="manager_user_id">
            <option value="0"><?= te('projects.none') ?></option>
            <?php $curMgr = (int)($p['MANAGER_USER_ID'] ?? 0); ?>
            <?php foreach ($staff as $u): ?>
                <?php $sid = (int)($u['id'] ?? 0); $sname = (string)($u['name'] ?? $u['login'] ?? ('#' . $sid)); ?>
                <option value="<?= $sid ?>" <?= $curMgr === $sid ? 'selected' : '' ?>><?= e($sname) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php endif; ?>
    <label><?= te('projects.field.start_date') ?>
        <input type="date" name="start_date" value="<?= e((string)($p['START_DATE'] ?? '')) ?>">
    </label>
    <label><?= te('projects.field.planned_end_date') ?>
        <input type="date" name="planned_end_date" value="<?= e((string)($p['PLANNED_END_DATE'] ?? '')) ?>">
    </label>
    <label><?= te('projects.field.actual_end_date') ?>
        <input type="date" name="actual_end_date" value="<?= e((string)($p['ACTUAL_END_DATE'] ?? '')) ?>">
    </label>
    <label><?= te('projects.field.description') ?>
        <textarea name="description" rows="4"><?= e((string)($p['DESCRIPTION'] ?? '')) ?></textarea>
    </label>
    <label><?= te('projects.field.instructions') ?>
        <textarea name="instructions" rows="4"><?= e((string)($p['INSTRUCTIONS'] ?? '')) ?></textarea>
    </label>
    <p class="form-hint"><?= te('projects.field.instructions_hint') ?></p>
    <input type="hidden" name="memory_isolated" value="0">
    <label class="check"><input type="checkbox" name="memory_isolated" value="1"<?= !empty($p['MEMORY_ISOLATED']) ? ' checked' : '' ?>> <?= te('projects.field.memory_isolated') ?></label>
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
