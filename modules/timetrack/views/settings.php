<?php
declare(strict_types=1);
/** @var int $idleGapMin */
/** @var int $rawRetentionDays */
/** @var string $userTimezone */
/** @var list<array<string,mixed>> $devices */
/** @var list<array<string,mixed>> $projects */
/** @var array<int,list<string>> $folderRules */
/** @var list<array<string,mixed>> $staff */
/** @var array<int,string> $staffNames */
/** @var string $issuedToken */
/** @var string $error */
?>
<section class="page-head">
    <h1><?= te('timetrack.title.settings') ?></h1>
</section>

<?php if ($error !== ''): ?>
    <div class="flash flash-error"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($issuedToken !== ''): ?>
    <div class="flash flash-ok">
        <div><?= te('timetrack.token_once') ?></div>
        <code><?= e($issuedToken) ?></code>
    </div>
<?php endif; ?>

<div class="card" style="margin-bottom:16px">
    <form class="form" method="post" action="/timetrack/settings">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="save_settings">
        <div class="form-row">
            <label><?= te('timetrack.field.idle_gap_min') ?></label>
            <input type="number" min="1" max="180" name="idle_gap_min" value="<?= $idleGapMin ?>">
        </div>
        <div class="form-row">
            <label><?= te('timetrack.field.raw_retention_days') ?></label>
            <input type="number" min="7" max="3650" name="raw_retention_days" value="<?= $rawRetentionDays ?>">
        </div>
        <div class="page-actions">
            <button class="btn-primary" type="submit"><?= te('timetrack.action.save') ?></button>
        </div>
    </form>
    <form method="post" action="/timetrack/settings" style="margin-top:12px">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="recalc">
        <button class="btn-secondary" type="submit"><?= te('timetrack.action.recalc') ?></button>
    </form>
</div>

<div class="card" style="margin-bottom:16px">
    <h3><?= te('timetrack.action.create_device') ?></h3>
    <form class="filters" method="post" action="/timetrack/settings">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="create_device">
        <select name="user_id">
            <?php foreach ($staff as $u): ?>
                <?php $sid = (int)($u['id'] ?? 0); $sname = (string)($u['name'] ?? $u['login'] ?? ('#' . $sid)); ?>
                <option value="<?= $sid ?>"><?= e($sname) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="device_id" required placeholder="<?= te('timetrack.field.device_id') ?>">
        <input type="text" name="label" placeholder="<?= te('timetrack.field.device_label') ?>">
        <button class="btn-primary" type="submit"><?= te('timetrack.action.create_device') ?></button>
    </form>

    <?php if (!empty($devices)): ?>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th><?= te('timetrack.field.user') ?></th>
                        <th><?= te('timetrack.field.device_id') ?></th>
                        <th>Prefix</th>
                        <th>Events</th>
                        <th>Last ingest</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($devices as $d): ?>
                        <tr>
                            <td><?= (int)$d['ID'] ?></td>
                            <td><?= e($staffNames[(int)$d['USER_ID']] ?? ('#' . (int)$d['USER_ID'])) ?></td>
                            <td><?= e((string)$d['DEVICE_ID']) ?> (<?= e((string)$d['LABEL']) ?>)</td>
                            <td><code><?= e((string)$d['TOKEN_PREFIX']) ?>...</code></td>
                            <td><?= (int)$d['EVENTS_ACCEPTED'] ?></td>
                            <td><?= e((string)($d['LAST_INGEST_AT'] ?? '')) ?></td>
                            <td>
                                <?php if ((int)$d['ENABLED'] === 1): ?>
                                    <form method="post" action="/timetrack/settings">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="revoke_device">
                                        <input type="hidden" name="device_row_id" value="<?= (int)$d['ID'] ?>">
                                        <button class="btn-danger btn-sm" type="submit"><?= te('timetrack.action.revoke') ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h3><?= te('timetrack.field.folder_rules') ?></h3>
    <?php foreach ($projects as $pr): ?>
        <?php $pid = (int)$pr['ID']; $curRules = implode("\n", $folderRules[$pid] ?? []); ?>
        <form method="post" action="/timetrack/settings" style="margin-bottom:12px">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="save_project_rules">
            <input type="hidden" name="project_id" value="<?= $pid ?>">
            <label><strong><?= e((string)$pr['NAME']) ?></strong></label>
            <textarea name="folder_rules" rows="2" style="width:100%"><?= e($curRules) ?></textarea>
            <button class="btn-secondary btn-sm" type="submit"><?= te('timetrack.action.save') ?></button>
        </form>
    <?php endforeach; ?>
</div>
