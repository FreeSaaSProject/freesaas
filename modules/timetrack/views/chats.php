<?php
declare(strict_types=1);
/** @var array<string,mixed> $filters */
/** @var list<array<string,mixed>> $rows */
/** @var array<int,string> $projectOptions */
/** @var array<int,string> $projNames */
?>
<section class="page-head">
    <h1><?= te('timetrack.title.chats') ?></h1>
</section>

<form class="filters" method="get" action="/timetrack/chats">
    <input type="search" name="q" value="<?= e((string)$filters['q']) ?>" placeholder="<?= te('timetrack.field.title') ?>">
    <select name="project_id">
        <option value="0"><?= te('timetrack.field.project') ?>: <?= te('timetrack.all') ?></option>
        <?php foreach ($projectOptions as $pid => $pname): ?>
            <option value="<?= (int)$pid ?>" <?= (int)$filters['project_id'] === (int)$pid ? 'selected' : '' ?>><?= e($pname) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn-secondary" type="submit"><?= te('timetrack.action.filter') ?></button>
</form>

<?php if (empty($rows)): ?>
    <p class="muted"><?= te('timetrack.empty') ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= te('timetrack.field.title') ?></th>
                    <th><?= te('timetrack.field.project') ?></th>
                    <th><?= te('timetrack.field.workspace') ?></th>
                    <th><?= te('timetrack.field.turns') ?></th>
                    <th><?= te('timetrack.field.method') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $c): ?>
                    <?php $pid = (int)$c['CURRENT_PROJECT_ID']; ?>
                    <tr>
                        <td><a href="/timetrack/chats/<?= (int)$c['ID'] ?>"><?= e((string)($c['CURRENT_TITLE'] ?: $c['EXTERNAL_CHAT_ID'])) ?></a></td>
                        <td><?= $pid > 0 ? e($projNames[$pid] ?? ('#' . $pid)) : '<span class="tt-badge tt-badge--warn">' . te('timetrack.unassigned') . '</span>' ?></td>
                        <td><code><?= e((string)$c['WORKSPACE_PATH']) ?></code></td>
                        <td><?= (int)$c['TURNS_COUNT'] ?></td>
                        <td><?= e((string)$c['BINDING_METHOD']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
