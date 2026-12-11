<?php
declare(strict_types=1);
/** @var array<string, mixed> $config */
/** @var array{ready:bool,enabled:int,total:int,pct:int} $readiness */
/** @var list<array<string, mixed>> $doctors */
/** @var list<array<string, mixed>> $services */
/** @var array<int, string> $staffMap */
/** @var int $appointmentsCount */
/** @var list<array<string, mixed>> $logs */
/** @var bool $canEdit */
/** @var bool $canSettings */
?>
<div class="page-head">
    <h1><?php te('prodoctorov.title.status'); ?></h1>
    <div class="page-actions">
        <?php if ($canEdit): ?>
            <form method="post" action="/prodoctorov" style="display:inline">
                <input type="hidden" name="action" value="ping">
                <button type="submit" class="btn"><?php te('prodoctorov.btn.ping'); ?></button>
            </form>
            <form method="post" action="/prodoctorov" style="display:inline">
                <input type="hidden" name="action" value="push_schedule">
                <button type="submit" class="btn btn-primary"><?php te('prodoctorov.btn.push_schedule'); ?></button>
            </form>
            <form method="post" action="/prodoctorov" style="display:inline">
                <input type="hidden" name="action" value="push_services">
                <button type="submit" class="btn"><?php te('prodoctorov.btn.push_services'); ?></button>
            </form>
            <form method="post" action="/prodoctorov" style="display:inline">
                <input type="hidden" name="action" value="sync_meta">
                <button type="submit" class="btn"><?php te('prodoctorov.btn.sync_meta'); ?></button>
            </form>
        <?php endif; ?>
        <?php if ($canSettings): ?>
            <a class="btn" href="/prodoctorov/settings"><?php te('prodoctorov.btn.settings'); ?></a>
        <?php endif; ?>
    </div>
</div>

<div class="card" style="margin-bottom:16px">
    <p>
        <strong><?php te('prodoctorov.status.mode'); ?>:</strong>
        <?= e($config['mode'] === 'live' ? t('prodoctorov.mode.live') : t('prodoctorov.mode.stub')) ?>
        &nbsp;|&nbsp;
        <strong><?php te('prodoctorov.status.doctors_bound'); ?>:</strong> <?= (int)$readiness['enabled'] ?>
        &nbsp;|&nbsp;
        <strong><?php te('prodoctorov.status.services_bound'); ?>:</strong> <?= count($services) ?>
        &nbsp;|&nbsp;
        <strong><?php te('prodoctorov.status.appointments'); ?>:</strong> <?= (int)$appointmentsCount ?>
    </p>
    <p>
        <strong><?php te('prodoctorov.status.readiness'); ?>:</strong>
        <?php if ($readiness['ready']): ?>
            <span class="badge badge-ok"><?php te('prodoctorov.status.ready_ok'); ?></span>
        <?php else: ?>
            <span class="badge badge-warn">
                <?= e(t('prodoctorov.status.ready_warn', [
                    'enabled' => (string)$readiness['enabled'],
                    'total' => (string)$readiness['total'],
                    'pct' => (string)$readiness['pct'],
                ])) ?>
            </span>
        <?php endif; ?>
    </p>
</div>

<h2><?php te('prodoctorov.section.doctors'); ?></h2>
<?php if ($doctors === []): ?>
    <p class="muted"><?php te('prodoctorov.empty.doctors'); ?></p>
<?php else: ?>
    <table class="table">
        <thead>
            <tr>
                <th><?php te('prodoctorov.col.doctor'); ?></th>
                <th><?php te('prodoctorov.col.external_id'); ?></th>
                <th><?php te('prodoctorov.col.specialty'); ?></th>
                <th><?php te('prodoctorov.col.booking'); ?></th>
                <th><?php te('prodoctorov.col.rating'); ?></th>
                <th><?php te('prodoctorov.col.profile'); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($doctors as $doc): ?>
                <?php $uid = (int)($doc['USER_ID'] ?? 0); ?>
                <tr>
                    <td><a href="/users/<?= $uid ?>/edit"><?= e($staffMap[$uid] ?? ('#' . $uid)) ?></a></td>
                    <td><?= e((string)($doc['EXTERNAL_ID'] ?? '')) ?></td>
                    <td><?= e((string)($doc['SPECIALTY'] ?? '')) ?></td>
                    <td><?= !empty($doc['BOOKING_ENABLED']) ? e(t('prodoctorov.yes')) : e(t('prodoctorov.no')) ?></td>
                    <td><?= $doc['RATING'] !== null ? e(number_format((float)$doc['RATING'], 2, '.', '')) : '—' ?></td>
                    <td>
                        <?php if (!empty($doc['PROFILE_URL'])): ?>
                            <a href="<?= e((string)$doc['PROFILE_URL']) ?>" target="_blank" rel="noopener noreferrer"><?php te('prodoctorov.col.profile'); ?></a>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<h2 style="margin-top:24px"><?php te('prodoctorov.section.log'); ?></h2>
<?php if ($logs === []): ?>
    <p class="muted"><?php te('prodoctorov.empty.log'); ?></p>
<?php else: ?>
    <table class="table">
        <thead>
            <tr>
                <th><?php te('prodoctorov.col.time'); ?></th>
                <th><?php te('prodoctorov.col.action'); ?></th>
                <th><?php te('prodoctorov.col.status'); ?></th>
                <th><?php te('prodoctorov.col.details'); ?></th>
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
