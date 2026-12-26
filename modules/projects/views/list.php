<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $rows */
/** @var array<string,mixed> $filters */
/** @var array<int,string> $managerOptions */
/** @var array<int,string> $memberOptions */
/** @var list<string> $extraFiltersHtml */
/** @var list<string> $extraTopHtml */
/** @var list<array{key:string,label:string,cells:array<int,string>}> $extraColumns */
/** @var bool $canCreate */
?>
<section class="page-head">
    <h1><?= te('projects.title.list') ?></h1>
    <?php if ($canCreate): ?>
        <div class="page-actions">
            <a class="btn-primary" href="/projects/new"><?= te('projects.action.new') ?></a>
        </div>
    <?php endif; ?>
</section>

<form class="filters" method="get" action="/projects">
    <input type="search" name="q" value="<?= e((string)$filters['q']) ?>" placeholder="<?= te('projects.field.search') ?>" onsearch="this.form.submit()">
    <select name="status" onchange="this.form.submit()">
        <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>><?= te('projects.status.all') ?></option>
        <?php foreach (ProjectsRepository::STATUSES as $st): ?>
            <option value="<?= e($st) ?>" <?= $filters['status'] === $st ? 'selected' : '' ?>><?= te('projects.status.' . $st) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="manager_id" onchange="this.form.submit()">
        <option value="0"><?= te('projects.field.manager') ?>: <?= te('projects.none') ?></option>
        <?php foreach ($managerOptions as $sid => $sname): ?>
            <option value="<?= (int)$sid ?>" <?= (int)$filters['manager_id'] === (int)$sid ? 'selected' : '' ?>><?= e($sname) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="member_id" onchange="this.form.submit()">
        <option value="0"><?= te('projects.field.user') ?>: <?= te('projects.none') ?></option>
        <?php foreach ($memberOptions as $sid => $sname): ?>
            <option value="<?= (int)$sid ?>" <?= (int)$filters['member_id'] === (int)$sid ? 'selected' : '' ?>><?= e($sname) ?></option>
        <?php endforeach; ?>
    </select>
    <?php foreach ($extraFiltersHtml as $fHtml): ?>
        <?= $fHtml ?>
    <?php endforeach; ?>
    <a class="btn-ghost" href="/projects"><?= te('projects.action.reset') ?></a>
</form>

<?php foreach ($extraTopHtml as $topHtml): ?>
    <?= $topHtml ?>
<?php endforeach; ?>

<?php if (empty($rows)): ?>
    <p class="muted"><?= te('projects.empty') ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= te('projects.field.name') ?></th>
                    <th><?= te('projects.field.code') ?></th>
                    <th><?= te('projects.field.status') ?></th>
                    <th><?= te('projects.field.manager') ?></th>
                    <th><?= te('projects.field.members_count') ?></th>
                    <?php foreach ($extraColumns as $col): ?>
                        <th><?= e((string)($col['label'] ?? '')) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $p): ?>
                    <?php
                    $pid = (int)$p['ID'];
                    $mgrId = (int)($p['MANAGER_USER_ID'] ?? 0);
                    $aliases = is_array($p['aliases'] ?? null) ? $p['aliases'] : [];
                    ?>
                    <tr>
                        <td>
                            <a href="/projects/<?= $pid ?>"><strong><?= e((string)$p['NAME']) ?></strong></a><?php if (ProjectsRepository::isPersonal($p)): ?> <span class="projects-badge"><?= te('projects.badge.personal') ?></span><?php endif; ?>
                            <?php if (!empty($aliases)): ?>
                                <div class="projects-aliases projects-aliases--sub">
                                    <?php foreach ($aliases as $al): ?>
                                        <span class="projects-badge"><?= e((string)$al) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td><?php if (!ProjectsRepository::isPersonal($p)): ?><code><?= e((string)$p['CODE']) ?></code><?php endif; ?></td>
                        <td><span class="projects-badge projects-badge--<?= e((string)$p['STATUS']) ?>"><?= te('projects.status.' . (string)$p['STATUS']) ?></span></td>
                        <td><?= $mgrId > 0 ? UsersRepository::badgeHtml($mgrId, true, true) : '<span class="muted">—</span>' ?></td>
                        <td><?= (int)($p['ACTIVE_MEMBERS_COUNT'] ?? 0) ?></td>
                        <?php foreach ($extraColumns as $col): ?>
                            <td><?= (string)($col['cells'][$pid] ?? '<span class="muted">—</span>') ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
