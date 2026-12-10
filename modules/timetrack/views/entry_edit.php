<?php
declare(strict_types=1);
/** @var bool $isEdit */
/** @var array<string,mixed>|null $entry */
/** @var list<array<string,mixed>> $projects */
/** @var string $error */

$eRow = $entry ?? [];
$durMin = isset($eRow['DURATION_SEC']) ? round(((int)$eRow['DURATION_SEC']) / 60, 1) : '';
?>
<section class="page-head">
    <h1><?= $isEdit ? te('timetrack.title.entry_edit') : te('timetrack.title.entry_new') ?></h1>
</section>

<?php if ($error !== ''): ?>
    <div class="flash flash-error"><?= e($error) ?></div>
<?php endif; ?>

<form class="form" method="post" action="<?= $isEdit ? '/timetrack/entries/' . (int)$eRow['ID'] . '/edit' : '/timetrack/entries/new' ?>">
    <?= Csrf::field() ?>
    <div class="form-row">
        <label><?= te('timetrack.field.project') ?></label>
        <select name="project_id">
            <option value="0"><?= te('timetrack.unassigned') ?></option>
            <?php $curP = (int)($eRow['PROJECT_ID'] ?? 0); ?>
            <?php foreach ($projects as $pr): ?>
                <option value="<?= (int)$pr['ID'] ?>" <?= $curP === (int)$pr['ID'] ? 'selected' : '' ?>><?= e((string)$pr['NAME']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-row">
        <label><?= te('timetrack.field.duration_min') ?> *</label>
        <input type="number" step="0.5" min="0.5" name="duration_min" value="<?= e((string)$durMin) ?>">
    </div>
    <div class="form-row">
        <label><?= te('timetrack.field.actor') ?></label>
        <select name="actor_kind">
            <?php $curAk = (string)($eRow['ACTOR_KIND'] ?? 'human'); ?>
            <?php foreach (['human', 'agent', 'subagent'] as $ak): ?>
                <option value="<?= e($ak) ?>" <?= $curAk === $ak ? 'selected' : '' ?>><?= te('timetrack.actor.' . $ak) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-row">
        <label><?= te('timetrack.field.activity') ?></label>
        <input type="text" name="activity_kind" value="<?= e((string)($eRow['ACTIVITY_KIND'] ?? 'work')) ?>">
    </div>
    <div class="form-row">
        <label><?= te('timetrack.field.title') ?></label>
        <input type="text" name="title" value="<?= e((string)($eRow['TITLE'] ?? '')) ?>">
    </div>
    <div class="form-row">
        <label><?= te('timetrack.field.note') ?></label>
        <textarea name="note" rows="3"><?= e((string)($eRow['NOTE'] ?? '')) ?></textarea>
    </div>
    <div class="page-actions">
        <button class="btn-primary" type="submit"><?= te('timetrack.action.save') ?></button>
    </div>
</form>

<?php if ($isEdit): ?>
    <div class="page-actions" style="margin-top:16px">
        <form class="inline-form" method="post" action="/timetrack/entries/<?= (int)$eRow['ID'] ?>/edit">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="exclude">
            <button class="btn-secondary" type="submit"><?= te('timetrack.action.exclude') ?></button>
        </form>
        <form class="inline-form" method="post" action="/timetrack/entries/<?= (int)$eRow['ID'] ?>/edit">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="delete">
            <button class="btn-danger" type="submit"><?= te('timetrack.action.delete') ?></button>
        </form>
    </div>
<?php endif; ?>
