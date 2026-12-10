<?php
declare(strict_types=1);
/** @var array<string,mixed> $filters */
/** @var list<array<string,mixed>> $rows */
/** @var array<int,string> $projectOptions */
/** @var array<int,string> $projNames */
/** @var array<int,string> $staffNames */
/** @var bool $canLog */
/** @var bool $canEdit */
?>
<section class="page-head">
    <h1><?= te('timetrack.title.entries') ?></h1>
    <?php if ($canLog): ?>
        <div class="page-actions">
            <a class="btn-primary" href="/timetrack/entries/new"><?= te('timetrack.action.new_entry') ?></a>
        </div>
    <?php endif; ?>
</section>

<form class="filters" method="get" action="/timetrack/entries">
    <input type="date" name="date_from" value="<?= e((string)$filters['date_from']) ?>">
    <input type="date" name="date_to" value="<?= e((string)$filters['date_to']) ?>">
    <select name="project_id">
        <option value="0"><?= te('timetrack.field.project') ?>: <?= te('timetrack.all') ?></option>
        <?php foreach ($projectOptions as $pid => $pname): ?>
            <option value="<?= (int)$pid ?>" <?= (int)$filters['project_id'] === (int)$pid ? 'selected' : '' ?>><?= e($pname) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="actor_kind">
        <option value=""><?= te('timetrack.field.actor') ?>: <?= te('timetrack.all') ?></option>
        <?php foreach (['human', 'agent', 'subagent'] as $ak): ?>
            <option value="<?= e($ak) ?>" <?= $filters['actor_kind'] === $ak ? 'selected' : '' ?>><?= te('timetrack.actor.' . $ak) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn-secondary" type="submit"><?= te('timetrack.action.filter') ?></button>
</form>

<?php if (empty($rows)): ?>
    <p class="muted"><?= te('timetrack.empty') ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= te('timetrack.field.started_ts') ?></th>
                    <th><?= te('timetrack.field.user') ?></th>
                    <th><?= te('timetrack.field.project') ?></th>
                    <th><?= te('timetrack.field.actor') ?></th>
                    <th><?= te('timetrack.field.duration') ?></th>
                    <th><?= te('timetrack.field.source') ?></th>
                    <th><?= te('timetrack.field.title') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                    <?php $pid = (int)$r['PROJECT_ID']; $uid = (int)$r['USER_ID']; ?>
                    <tr>
                        <td><?= e((string)($r['STARTED_TS'] ?? $r['CREATED_AT'])) ?></td>
                        <td><?= e($staffNames[$uid] ?? ('#' . $uid)) ?></td>
                        <td><?= $pid > 0 ? e($projNames[$pid] ?? ('#' . $pid)) : te('timetrack.unassigned') ?></td>
                        <td><span class="tt-badge tt-badge--<?= e((string)$r['ACTOR_KIND']) ?>"><?= te('timetrack.actor.' . (string)$r['ACTOR_KIND']) ?></span></td>
                        <td><?= e(TimetrackRepository::formatHours((int)$r['DURATION_SEC'])) ?> h</td>
                        <td><?= e((string)$r['SOURCE']) ?></td>
                        <td>
                            <?php if ($canEdit): ?>
                                <a href="/timetrack/entries/<?= (int)$r['ID'] ?>/edit"><?= e((string)($r['TITLE'] ?: ('#' . (int)$r['ID']))) ?></a>
                            <?php else: ?>
                                <?= e((string)$r['TITLE']) ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
