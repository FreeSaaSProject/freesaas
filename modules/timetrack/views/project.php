<?php
declare(strict_types=1);
/** @var array<string,mixed> $project */
/** @var string $dateFrom */
/** @var string $dateTo */
/** @var array<string,mixed> $totals */
/** @var list<array<string,mixed>> $groups */
/** @var array<int,string> $staffNames */
?>
<section class="page-head">
    <h1><?= te('timetrack.title.project') ?>: <?= e((string)$project['NAME']) ?></h1>
</section>

<form class="filters" method="get" action="/timetrack/project/<?= (int)$project['ID'] ?>">
    <input type="date" name="date_from" value="<?= e($dateFrom) ?>">
    <input type="date" name="date_to" value="<?= e($dateTo) ?>">
    <button class="btn-secondary" type="submit"><?= te('timetrack.action.filter') ?></button>
</form>

<div class="tt-kpi-grid">
    <div class="tt-kpi"><div class="tt-kpi-label"><?= te('timetrack.field.human_hours') ?></div><div class="tt-kpi-val"><?= e(TimetrackRepository::formatHours((int)$totals['human_sec'])) ?></div></div>
    <div class="tt-kpi"><div class="tt-kpi-label"><?= te('timetrack.field.agent_hours') ?></div><div class="tt-kpi-val"><?= e(TimetrackRepository::formatHours((int)$totals['agent_sec'])) ?></div></div>
    <div class="tt-kpi"><div class="tt-kpi-label"><?= te('timetrack.field.subagent_hours') ?></div><div class="tt-kpi-val"><?= e(TimetrackRepository::formatHours((int)$totals['subagent_sec'])) ?></div></div>
    <div class="tt-kpi"><div class="tt-kpi-label"><?= te('timetrack.field.estimated_share') ?></div><div class="tt-kpi-val"><?= e((string)$totals['estimated_share']) ?>%</div></div>
</div>

<?php if (empty($groups)): ?>
    <p class="muted"><?= te('timetrack.empty') ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= te('timetrack.field.user') ?></th>
                    <th><?= te('timetrack.field.human_hours') ?></th>
                    <th><?= te('timetrack.field.agent_hours') ?></th>
                    <th><?= te('timetrack.field.subagent_hours') ?></th>
                    <th><?= te('timetrack.field.estimated_share') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($groups as $g): ?>
                    <?php $uid = (int)$g['g2']; ?>
                    <tr>
                        <td><a href="/timetrack/user/<?= $uid ?>"><?= e($staffNames[$uid] ?? ('#' . $uid)) ?></a></td>
                        <td><?= e(TimetrackRepository::formatHours((int)$g['human_sec'])) ?></td>
                        <td><?= e(TimetrackRepository::formatHours((int)$g['agent_sec'])) ?></td>
                        <td><?= e(TimetrackRepository::formatHours((int)$g['subagent_sec'])) ?></td>
                        <td><?= e((string)$g['estimated_share']) ?>%</td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
