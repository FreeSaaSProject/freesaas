<?php
declare(strict_types=1);
/** @var array<string,mixed> $chat */
/** @var list<array<string,mixed>> $entries */
/** @var list<array<string,mixed>> $projects */
/** @var bool $canEdit */
?>
<section class="page-head">
    <h1><?= e((string)($chat['CURRENT_TITLE'] ?: $chat['EXTERNAL_CHAT_ID'])) ?></h1>
</section>

<div class="card" style="margin-bottom:16px">
    <p><strong><?= te('timetrack.field.workspace') ?>:</strong> <code><?= e((string)$chat['WORKSPACE_PATH']) ?></code></p>
    <p><strong><?= te('timetrack.field.turns') ?>:</strong> <?= (int)$chat['TURNS_COUNT'] ?> | <strong><?= te('timetrack.field.method') ?>:</strong> <?= e((string)$chat['BINDING_METHOD']) ?></p>

    <?php if ($canEdit): ?>
        <form class="filters" method="post" action="/timetrack/chats/<?= (int)$chat['ID'] ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="bind">
            <select name="project_id">
                <option value="0"><?= te('timetrack.unassigned') ?></option>
                <?php $curP = (int)$chat['CURRENT_PROJECT_ID']; ?>
                <?php foreach ($projects as $pr): ?>
                    <option value="<?= (int)$pr['ID'] ?>" <?= $curP === (int)$pr['ID'] ? 'selected' : '' ?>><?= e((string)$pr['NAME']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="work_title" value="<?= e((string)$chat['CURRENT_WORK_TITLE']) ?>" placeholder="<?= te('timetrack.field.title') ?>">
            <button class="btn-primary" type="submit"><?= te('timetrack.action.bind') ?></button>
        </form>
        <form method="post" action="/timetrack/chats/<?= (int)$chat['ID'] ?>" style="margin-top:8px">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="exclude">
            <button class="btn-secondary btn-sm" type="submit"><?= te('timetrack.action.exclude') ?></button>
        </form>
    <?php endif; ?>
</div>

<?php if (empty($entries)): ?>
    <p class="muted"><?= te('timetrack.empty') ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= te('timetrack.field.started_ts') ?></th>
                    <th><?= te('timetrack.field.actor') ?></th>
                    <th><?= te('timetrack.field.method') ?></th>
                    <th><?= te('timetrack.field.duration') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($entries as $r): ?>
                    <tr>
                        <td><?= e((string)($r['STARTED_TS'] ?? '')) ?></td>
                        <td><span class="tt-badge tt-badge--<?= e((string)$r['ACTOR_KIND']) ?>"><?= te('timetrack.actor.' . (string)$r['ACTOR_KIND']) ?></span></td>
                        <td><?= te('timetrack.method.' . (string)$r['MEASUREMENT_METHOD']) ?></td>
                        <td><?= e(TimetrackRepository::formatHours((int)$r['DURATION_SEC'])) ?> h</td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
