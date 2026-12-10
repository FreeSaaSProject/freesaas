<?php
declare(strict_types=1);
/** @var int $targetUserId */
/** @var string $userName */
/** @var string $dateFrom */
/** @var string $dateTo */
/** @var list<array<string,mixed>> $rows */
?>
<section class="page-head">
    <h1><?= te('timetrack.title.user') ?>: <?= e($userName) ?></h1>
</section>

<form class="filters" method="get" action="/timetrack/user/<?= $targetUserId ?>">
    <input type="date" name="date_from" value="<?= e($dateFrom) ?>">
    <input type="date" name="date_to" value="<?= e($dateTo) ?>">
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
                    <th><?= te('timetrack.field.actor') ?></th>
                    <th><?= te('timetrack.field.method') ?></th>
                    <th><?= te('timetrack.field.duration') ?></th>
                    <th><?= te('timetrack.field.source') ?></th>
                    <th><?= te('timetrack.field.title') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><?= e((string)($r['STARTED_TS'] ?? $r['CREATED_AT'])) ?></td>
                        <td><span class="tt-badge tt-badge--<?= e((string)$r['ACTOR_KIND']) ?>"><?= te('timetrack.actor.' . (string)$r['ACTOR_KIND']) ?></span></td>
                        <td><?= te('timetrack.method.' . (string)$r['MEASUREMENT_METHOD']) ?></td>
                        <td><?= e(TimetrackRepository::formatHours((int)$r['DURATION_SEC'])) ?> h</td>
                        <td><?= e((string)$r['SOURCE']) ?></td>
                        <td><a href="/timetrack/entries/<?= (int)$r['ID'] ?>/edit"><?= e((string)($r['TITLE'] ?: ('#' . (int)$r['ID']))) ?></a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
