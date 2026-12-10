<?php
declare(strict_types=1);
/** @var array<string,mixed> $project */
/** @var list<array<string,mixed>> $members */
/** @var array<int,string> $staffNames */
/** @var array<int,string> $aiNames */
/** @var list<array<string,mixed>> $sections */
/** @var bool $canEdit */
/** @var bool $canManageMembers */

$pid = (int)$project['ID'];
$mgrId = (int)($project['MANAGER_USER_ID'] ?? 0);
?>
<section class="page-head">
    <h1><?= e((string)$project['NAME']) ?></h1>
    <div class="page-actions">
        <a class="btn-secondary" href="/projects/<?= $pid ?>/members"><?= te('projects.action.members') ?></a>
        <?php if ($canEdit): ?>
            <a class="btn-primary" href="/projects/<?= $pid ?>/edit"><?= te('projects.action.edit') ?></a>
        <?php endif; ?>
    </div>
</section>

<div class="projects-meta-grid">
    <div class="projects-meta-card">
        <div class="projects-meta-label"><?= te('projects.field.code') ?></div>
        <div class="projects-meta-value"><code><?= e((string)$project['CODE']) ?></code></div>
    </div>
    <div class="projects-meta-card">
        <div class="projects-meta-label"><?= te('projects.field.status') ?></div>
        <div class="projects-meta-value">
            <span class="projects-badge projects-badge--<?= e((string)$project['STATUS']) ?>"><?= te('projects.status.' . (string)$project['STATUS']) ?></span>
        </div>
    </div>
    <div class="projects-meta-card">
        <div class="projects-meta-label"><?= te('projects.field.manager') ?></div>
        <div class="projects-meta-value"><?= $mgrId > 0 ? e($staffNames[$mgrId] ?? ('#' . $mgrId)) : te('projects.none') ?></div>
    </div>
    <div class="projects-meta-card">
        <div class="projects-meta-label"><?= te('projects.field.aliases') ?></div>
        <div class="projects-meta-value">
            <?php if (empty($project['aliases'])): ?>
                <?= te('projects.none') ?>
            <?php else: ?>
                <div class="projects-aliases">
                    <?php foreach ($project['aliases'] as $al): ?>
                        <span class="projects-badge"><?= e((string)$al) ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (trim((string)($project['DESCRIPTION'] ?? '')) !== ''): ?>
    <div class="card" style="margin-bottom:16px">
        <p><?= e_nl((string)$project['DESCRIPTION']) ?></p>
    </div>
<?php endif; ?>

<div class="card" style="margin-bottom:16px">
    <h3><?= te('projects.members.active_heading') ?></h3>
    <?php if (empty($members)): ?>
        <p class="muted"><?= te('projects.members.empty') ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th><?= te('projects.field.user') ?></th>
                        <th><?= te('projects.field.role') ?></th>
                        <th><?= te('projects.field.started_at') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($members as $m): ?>
                        <?php
                        $uid = (int)$m['USER_ID'];
                        $aid = (int)$m['AI_EMPLOYEE_ID'];
                        $label = $uid > 0 ? ($staffNames[$uid] ?? ('#' . $uid)) : ('AI: ' . ($aiNames[$aid] ?? ('#' . $aid)));
                        ?>
                        <tr>
                            <td><?= e($label) ?></td>
                            <td><?= te('projects.role.' . (string)$m['ROLE']) ?></td>
                            <td><?= e((string)$m['STARTED_AT']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php foreach ($sections as $sec): ?>
    <?php if (is_array($sec) && isset($sec['html']) && is_string($sec['html'])): ?>
        <div class="card" style="margin-bottom:16px">
            <?php if (!empty($sec['title'])): ?>
                <h3><?= e((string)$sec['title']) ?></h3>
            <?php endif; ?>
            <?= $sec['html'] ?>
        </div>
    <?php endif; ?>
<?php endforeach; ?>
