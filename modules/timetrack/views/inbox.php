<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $chats */
/** @var list<array<string,mixed>> $projects */
/** @var bool $canEdit */
?>
<section class="page-head">
    <h1><?= te('timetrack.title.inbox') ?></h1>
</section>

<?php if (empty($chats)): ?>
    <p class="muted"><?= te('timetrack.inbox.empty') ?></p>
<?php else: ?>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= te('timetrack.field.title') ?></th>
                    <th><?= te('timetrack.field.workspace') ?></th>
                    <th><?= te('timetrack.field.reason') ?></th>
                    <?php if ($canEdit): ?><th><?= te('timetrack.field.project') ?></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($chats as $c): ?>
                    <tr>
                        <td><a href="/timetrack/chats/<?= (int)$c['ID'] ?>"><?= e((string)($c['CURRENT_TITLE'] ?: $c['EXTERNAL_CHAT_ID'])) ?></a></td>
                        <td><code><?= e((string)$c['WORKSPACE_PATH']) ?></code></td>
                        <td><span class="tt-badge tt-badge--warn"><?= e((string)$c['REVIEW_REASON']) ?></span></td>
                        <?php if ($canEdit): ?>
                            <td>
                                <form method="post" action="/timetrack/inbox" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                                    <?= Csrf::field() ?>
                                    <input type="hidden" name="action" value="bind_chat">
                                    <input type="hidden" name="chat_id" value="<?= (int)$c['ID'] ?>">
                                    <select name="project_id" required>
                                        <option value=""><?= te('timetrack.field.project') ?></option>
                                        <?php foreach ($projects as $pr): ?>
                                            <option value="<?= (int)$pr['ID'] ?>"><?= e((string)$pr['NAME']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button class="btn-primary btn-sm" type="submit"><?= te('timetrack.action.bind') ?></button>
                                    <button class="btn-secondary btn-sm" type="submit" name="save_folder_rule" value="1"><?= te('timetrack.action.bind_and_rule') ?></button>
                                </form>
                                <form method="post" action="/timetrack/inbox" style="margin-top:4px">
                                    <?= Csrf::field() ?>
                                    <input type="hidden" name="action" value="exclude_chat">
                                    <input type="hidden" name="chat_id" value="<?= (int)$c['ID'] ?>">
                                    <button class="btn-ghost btn-sm" type="submit"><?= te('timetrack.action.exclude') ?></button>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
