<?php
declare(strict_types=1);
/** @var array<string,mixed> $filters */
/** @var array<string,mixed> $totals */
/** @var list<array<string,mixed>> $groups */
/** @var array<int,string> $projectOptions */
/** @var array<int,string> $projNames */
/** @var array<int,string> $userOptions */
/** @var array<int,string> $staffNames */
/** @var bool $canLog */
?>
<section class="page-head">
    <h1><?= te('timetrack.title.summary') ?></h1>
    <?php if ($canLog): ?>
        <div class="page-actions">
            <a class="btn-primary" href="/timetrack/entries/new"><?= te('timetrack.action.new_entry') ?></a>
        </div>
    <?php endif; ?>
</section>

<form class="filters" method="get" action="/timetrack">
    <input type="date" name="date_from" value="<?= e((string)$filters['date_from']) ?>">
    <input type="date" name="date_to" value="<?= e((string)$filters['date_to']) ?>">
    <select name="project_id">
        <option value="0"><?= te('timetrack.field.project') ?>: <?= te('timetrack.all') ?></option>
        <?php foreach ($projectOptions as $pid => $pname): ?>
            <option value="<?= (int)$pid ?>" <?= (int)$filters['project_id'] === (int)$pid ? 'selected' : '' ?>><?= e($pname) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="user_id">
        <option value="0"><?= te('timetrack.field.user') ?>: <?= te('timetrack.all') ?></option>
        <?php foreach ($userOptions as $sid => $sname): ?>
            <option value="<?= (int)$sid ?>" <?= (int)$filters['user_id'] === (int)$sid ? 'selected' : '' ?>><?= e($sname) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="group_by">
        <?php foreach (['project_user', 'user_project', 'project_chat', 'date_project'] as $gb): ?>
            <option value="<?= e($gb) ?>" <?= $filters['group_by'] === $gb ? 'selected' : '' ?>><?= te('timetrack.group.' . $gb) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn-secondary" type="submit"><?= te('timetrack.action.filter') ?></button>
</form>

<div class="tt-kpi-grid">
    <div class="tt-kpi">
        <div class="tt-kpi-label"><?= te('timetrack.field.human_hours') ?></div>
        <div class="tt-kpi-val"><?= e(TimetrackRepository::formatHours((int)$totals['human_sec'])) ?></div>
    </div>
    <div class="tt-kpi">
        <div class="tt-kpi-label"><?= te('timetrack.field.agent_hours') ?></div>
        <div class="tt-kpi-val"><?= e(TimetrackRepository::formatHours((int)$totals['agent_sec'])) ?></div>
    </div>
    <div class="tt-kpi">
        <div class="tt-kpi-label"><?= te('timetrack.field.subagent_hours') ?></div>
        <div class="tt-kpi-val"><?= e(TimetrackRepository::formatHours((int)$totals['subagent_sec'])) ?></div>
    </div>
    <div class="tt-kpi">
        <div class="tt-kpi-label"><?= te('timetrack.field.estimated_share') ?></div>
        <div class="tt-kpi-val"><?= e((string)$totals['estimated_share']) ?>%</div>
    </div>
</div>

<?php if (empty($groups)): ?>
    <p class="muted"><?= te('timetrack.empty') ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>#1</th>
                    <th>#2</th>
                    <th><?= te('timetrack.field.human_hours') ?></th>
                    <th><?= te('timetrack.field.agent_hours') ?></th>
                    <th><?= te('timetrack.field.subagent_hours') ?></th>
                    <th><?= te('timetrack.field.estimated_share') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($groups as $g): ?>
                    <?php
                    $gb = (string)$filters['group_by'];
                    if ($gb === 'user_project') {
                        $c1 = $staffNames[(int)$g['g1']] ?? ('#' . (int)$g['g1']);
                        $c2 = (int)$g['g2'] > 0 ? ($projNames[(int)$g['g2']] ?? ('#' . (int)$g['g2'])) : t('timetrack.unassigned');
                    } elseif ($gb === 'date_project') {
                        $c1 = (string)$g['g1'];
                        $c2 = (int)$g['g2'] > 0 ? ($projNames[(int)$g['g2']] ?? ('#' . (int)$g['g2'])) : t('timetrack.unassigned');
                    } elseif ($gb === 'project_chat') {
                        $c1 = (int)$g['g1'] > 0 ? ($projNames[(int)$g['g1']] ?? ('#' . (int)$g['g1'])) : t('timetrack.unassigned');
                        $c2 = '#' . (int)$g['g2'];
                    } else {
                        $c1 = (int)$g['g1'] > 0 ? ($projNames[(int)$g['g1']] ?? ('#' . (int)$g['g1'])) : t('timetrack.unassigned');
                        $c2 = $staffNames[(int)$g['g2']] ?? ('#' . (int)$g['g2']);
                    }
                    ?>
                    <tr>
                        <td><?= e($c1) ?></td>
                        <td><?= e($c2) ?></td>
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
