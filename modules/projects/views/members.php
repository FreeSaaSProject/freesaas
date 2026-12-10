<?php
declare(strict_types=1);
/** @var array<string,mixed> $project */
/** @var list<array<string,mixed>> $activeMembers */
/** @var list<array<string,mixed>> $endedMembers */
/** @var list<array<string,mixed>> $staff */
/** @var array<int,string> $staffNames */
/** @var array<int,string> $aiNames */
/** @var bool $canManage */
/** @var string $error */

$pid = (int)$project['ID'];
?>
<section class="page-head">
    <h1><?= te('projects.title.members') ?>: <?= e((string)$project['NAME']) ?></h1>
</section>

<?php if ($error !== ''): ?>
    <div class="flash flash-error"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($canManage): ?>
    <form class="filters" method="post" action="/projects/<?= $pid ?>/members">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="save">
        <select name="user_id">
            <option value="0"><?= te('projects.field.user') ?>: <?= te('projects.none') ?></option>
            <?php foreach ($staff as $u): ?>
                <?php $sid = (int)($u['id'] ?? 0); $sname = (string)($u['name'] ?? $u['login'] ?? ('#' . $sid)); ?>
                <option value="<?= $sid ?>"><?= e($sname) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if (!empty($aiNames)): ?>
            <select name="ai_employee_id">
                <option value="0"><?= te('projects.field.ai_employee') ?>: <?= te('projects.none') ?></option>
                <?php foreach ($aiNames as $aid => $aname): ?>
                    <option value="<?= (int)$aid ?>"><?= e($aname) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <select name="role">
            <?php foreach (ProjectMembersRepository::ROLES as $r): ?>
                <option value="<?= e($r) ?>"><?= te('projects.role.' . $r) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn-primary" type="submit"><?= te('projects.action.add_member') ?></button>
    </form>
<?php endif; ?>

<h3><?= te('projects.members.active_heading') ?></h3>
<?php if (empty($activeMembers)): ?>
    <p class="muted"><?= te('projects.members.empty') ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= te('projects.field.user') ?></th>
                    <th><?= te('projects.field.role') ?></th>
                    <th><?= te('projects.field.started_at') ?></th>
                    <?php if ($canManage): ?><th></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($activeMembers as $m): ?>
                    <?php
                    $uid = (int)$m['USER_ID'];
                    $aid = (int)$m['AI_EMPLOYEE_ID'];
                    $label = $uid > 0 ? ($staffNames[$uid] ?? ('#' . $uid)) : ('AI: ' . ($aiNames[$aid] ?? ('#' . $aid)));
                    ?>
                    <tr>
                        <td><?= e($label) ?></td>
                        <td><?= te('projects.role.' . (string)$m['ROLE']) ?></td>
                        <td><?= e((string)$m['STARTED_AT']) ?></td>
                        <?php if ($canManage): ?>
                            <td>
                                <?php if ($uid > 0 && $aid === 0 && $uid === (int)($project['MANAGER_USER_ID'] ?? 0)): ?>
                                    <span class="muted"><?= te('projects.members.current_manager_hint') ?></span>
                                <?php else: ?>
                                    <form method="post" action="/projects/<?= $pid ?>/members" onsubmit="return confirm(<?= tj('projects.confirm.end_member') ?>)">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="remove">
                                        <input type="hidden" name="member_id" value="<?= (int)$m['ID'] ?>">
                                        <button class="btn-secondary btn-sm" type="submit"><?= te('projects.action.end_member') ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php if (!empty($endedMembers)): ?>
    <h3 style="margin-top:20px"><?= te('projects.members.history_heading') ?></h3>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= te('projects.field.user') ?></th>
                    <th><?= te('projects.field.role') ?></th>
                    <th><?= te('projects.field.started_at') ?></th>
                    <th><?= te('projects.field.ended_at') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($endedMembers as $m): ?>
                    <?php
                    $uid = (int)$m['USER_ID'];
                    $aid = (int)$m['AI_EMPLOYEE_ID'];
                    $label = $uid > 0 ? ($staffNames[$uid] ?? ('#' . $uid)) : ('AI: ' . ($aiNames[$aid] ?? ('#' . $aid)));
                    ?>
                    <tr>
                        <td><?= e($label) ?></td>
                        <td><?= te('projects.role.' . (string)$m['ROLE']) ?></td>
                        <td><?= e((string)$m['STARTED_AT']) ?></td>
                        <td><?= e((string)($m['ENDED_AT'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
