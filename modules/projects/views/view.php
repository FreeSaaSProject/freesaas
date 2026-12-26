<?php
declare(strict_types=1);
/** @var array<string,mixed> $project */
/** @var list<array<string,mixed>> $members */
/** @var array<int,string> $staffNames */
/** @var array<int,string> $aiNames */
/** @var array<string,array<string,mixed>> $linkTypes */
/** @var list<array{type:string,label:string,items:list<array<string,mixed>>}> $linkedGroups */
/** @var array{open:int,overdue:int} $ticketSummary */
/** @var list<array<string,mixed>> $sections */
/** @var bool $canEdit */
/** @var bool $canManageMembers */

$pid = (int)$project['ID'];
$mgrId = (int)($project['MANAGER_USER_ID'] ?? 0);
?>
<section class="page-head">
    <h1><?= e((string)$project['NAME']) ?><?php if (ProjectsRepository::isPersonal($project)): ?> <span class="projects-badge"><?= te('projects.badge.personal') ?></span><?php endif; ?></h1>
    <div class="page-actions">
        <?php if (!empty($mailComposeHref)): ?>
            <a class="btn-sm" href="<?= e((string)$mailComposeHref) ?>"><?= te('mail.compose.action') ?></a>
        <?php endif; ?>
        <?php if (!ProjectsRepository::isPersonal($project)): ?>
        <a class="btn-secondary" href="/projects/<?= $pid ?>/members"><?= te('projects.action.members') ?></a>
        <?php endif; ?>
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

<?php $ticketSummary = is_array($ticketSummary ?? null) ? $ticketSummary : ['open' => 0, 'overdue' => 0]; ?>
<div class="card" style="margin-bottom:16px">
    <h3><?= te('projects.links.heading') ?></h3>
    <?php if ((int)$ticketSummary['open'] > 0): ?>
        <p class="muted">
            <?= e(t('projects.tickets.summary', ['open' => (string)(int)$ticketSummary['open']])) ?>
            <?php if ((int)$ticketSummary['overdue'] > 0): ?>
                <span class="projects-badge"><?= e(t('projects.tickets.overdue_count', ['n' => (string)(int)$ticketSummary['overdue']])) ?></span>
            <?php endif; ?>
        </p>
    <?php endif; ?>
    <?php if (empty($linkedGroups)): ?>
        <p class="muted"><?= te('projects.links.empty') ?></p>
    <?php else: ?>
        <?php foreach ($linkedGroups as $grp): ?>
            <div class="projects-links-group">
                <h4 class="projects-links-group-title"><?= e((string)$grp['label']) ?> <span class="muted">(<?= count($grp['items']) ?>)</span></h4>
                <div class="table-wrap">
                    <table class="data">
                        <tbody>
                            <?php foreach ($grp['items'] as $it): ?>
                                <tr>
                                    <td>
                                        <?php if (!empty($it['url'])): ?>
                                            <a href="<?= e((string)$it['url']) ?>"><strong><?= e((string)$it['title']) ?></strong></a>
                                        <?php else: ?>
                                            <strong><?= e((string)$it['title']) ?></strong>
                                        <?php endif; ?>
                                        <?php if (!empty($it['subtitle'])): ?>
                                            <div class="muted" style="font-size:12px"><?= e((string)$it['subtitle']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($it['note'])): ?>
                                            <div class="muted" style="font-size:12px"><?= e((string)$it['note']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="width:1%;white-space:nowrap">
                                        <?php if (!empty($it['badge'])): ?>
                                            <span class="projects-badge"><?= e((string)$it['badge']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <?php if ($canEdit): ?>
                                        <td style="width:1%;white-space:nowrap">
                                            <form method="post" action="/projects/<?= $pid ?>/links" onsubmit="return confirm(<?= tj('projects.links.confirm_detach') ?>)">
                                                <?= Csrf::field() ?>
                                                <input type="hidden" name="action" value="detach">
                                                <input type="hidden" name="link_id" value="<?= (int)$it['link_id'] ?>">
                                                <button class="btn-ghost btn-sm" type="submit"><?= te('projects.links.detach') ?></button>
                                            </form>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php if ($canEdit && !empty($linkTypes)): ?>
        <form method="post" action="/projects/<?= $pid ?>/links" class="projects-links-attach" style="margin-top:12px">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="attach">
            <h4 class="projects-links-group-title"><?= te('projects.links.attach_heading') ?></h4>
            <select name="entity_type" aria-label="<?= te('projects.links.type') ?>">
                <?php foreach ($linkTypes as $lt): ?>
                    <option value="<?= e((string)$lt['type']) ?>"<?= (string)$lt['type'] === 'ticket' ? ' selected' : '' ?>><?= e((string)$lt['label']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="number" name="entity_id" min="1" required placeholder="<?= te('projects.links.id_placeholder') ?>" aria-label="<?= te('projects.links.id_placeholder') ?>">
            <input type="text" name="note" maxlength="255" placeholder="<?= te('projects.links.note_placeholder') ?>">
            <button class="btn-primary btn-sm" type="submit"><?= te('projects.links.attach') ?></button>
        </form>
    <?php endif; ?>
</div>
