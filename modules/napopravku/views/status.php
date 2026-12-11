<?php
declare(strict_types=1);
/** @var array<string, mixed> $config */
/** @var list<array<string, mixed>> $doctors */
/** @var list<array<string, mixed>> $services */
/** @var array<int, string> $staffMap */
/** @var int $appointmentsCount */
/** @var list<array<string, mixed>> $logs */
/** @var bool $canEdit */
/** @var bool $canSettings */
?>
<div class="page-head">
    <h1><?php te('napopravku.title.status'); ?></h1>
    <div class="page-actions">
        <?php if ($canEdit): ?>
            <form method="post" action="/napopravku" style="display:inline">
                <input type="hidden" name="action" value="ping">
                <button type="submit" class="btn"><?php te('napopravku.btn.ping'); ?></button>
            </form>
            <form method="post" action="/napopravku" style="display:inline">
                <input type="hidden" name="action" value="push_catalog">
                <button type="submit" class="btn"><?php te('napopravku.btn.push_catalog'); ?></button>
            </form>
            <form method="post" action="/napopravku" style="display:inline">
                <input type="hidden" name="action" value="push_schedule">
                <button type="submit" class="btn btn-primary"><?php te('napopravku.btn.push_schedule'); ?></button>
            </form>
            <form method="post" action="/napopravku" style="display:inline">
                <input type="hidden" name="action" value="poll_appointments">
                <button type="submit" class="btn"><?php te('napopravku.btn.poll_appointments'); ?></button>
            </form>
        <?php endif; ?>
        <?php if ($canSettings): ?>
            <a class="btn" href="/napopravku/settings"><?php te('napopravku.btn.settings'); ?></a>
        <?php endif; ?>
    </div>
</div>

<div class="card" style="margin-bottom:16px">
    <p>
        <strong><?php te('napopravku.status.mode'); ?>:</strong>
        <?= e($config['mode'] === 'live' ? t('napopravku.mode.live') : t('napopravku.mode.stub')) ?>
        &nbsp;|&nbsp;
        <strong><?php te('napopravku.status.doctors_bound'); ?>:</strong> <?= count($doctors) ?>
        &nbsp;|&nbsp;
        <strong><?php te('napopravku.status.services_bound'); ?>:</strong> <?= count($services) ?>
        &nbsp;|&nbsp;
        <strong><?php te('napopravku.status.appointments'); ?>:</strong> <?= (int)$appointmentsCount ?>
    </p>
</div>

<h2><?php te('napopravku.section.doctors'); ?></h2>
<?php if ($doctors === []): ?>
    <p class="muted"><?php te('napopravku.empty.doctors'); ?></p>
<?php else: ?>
    <table class="table">
        <thead>
            <tr>
                <th><?php te('napopravku.col.doctor'); ?></th>
                <th><?php te('napopravku.col.external_id'); ?></th>
                <th><?php te('napopravku.col.specialty'); ?></th>
                <th><?php te('napopravku.col.booking'); ?></th>
                <th><?php te('napopravku.col.profile'); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($doctors as $doc): ?>
                <?php $uid = (int)($doc['USER_ID'] ?? 0); ?>
                <tr>
                    <td><a href="/users/<?= $uid ?>/edit"><?= e($staffMap[$uid] ?? ('#' . $uid)) ?></a></td>
                    <td><?= e((string)($doc['EXTERNAL_ID'] ?? '')) ?></td>
                    <td><?= e((string)($doc['SPECIALTY'] ?? '')) ?></td>
                    <td><?= !empty($doc['BOOKING_ENABLED']) ? e(t('napopravku.yes')) : e(t('napopravku.no')) ?></td>
                    <td>
                        <?php if (!empty($doc['PROFILE_URL'])): ?>
                            <a href="<?= e((string)$doc['PROFILE_URL']) ?>" target="_blank" rel="noopener noreferrer"><?php te('napopravku.col.profile'); ?></a>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<h2 style="margin-top:24px"><?php te('napopravku.section.log'); ?></h2>
<?php if ($logs === []): ?>
    <p class="muted"><?php te('napopravku.empty.log'); ?></p>
<?php else: ?>
    <table class="table">
        <thead>
            <tr>
                <th><?php te('napopravku.col.time'); ?></th>
                <th><?php te('napopravku.col.action'); ?></th>
                <th><?php te('napopravku.col.status'); ?></th>
                <th><?php te('napopravku.col.details'); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($logs as $row): ?>
                <tr>
                    <td><?= e(date('Y-m-d H:i:s', (int)($row['CREATED_AT'] ?? 0))) ?></td>
                    <td><?= e((string)($row['ACTION'] ?? '')) ?></td>
                    <td><?= e((string)($row['STATUS'] ?? '')) ?></td>
                    <td><?= e((string)($row['DETAILS'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
