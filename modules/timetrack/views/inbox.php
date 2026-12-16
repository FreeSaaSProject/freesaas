<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $chats */
/** @var list<array<string,mixed>> $projects */
/** @var bool $canEdit */
/** @var string $listId */
/** @var string $path */
/** @var array|null $bulkFlash */
$listId = (string)($listId ?? 'timetrack_inbox');
$path = (string)($path ?? '/timetrack/inbox');
$canEdit = !empty($canEdit);
$chats = is_array($chats ?? null) ? $chats : [];
$projects = is_array($projects ?? null) ? $projects : [];
?>
<section class="page-head">
    <h1><?= te('timetrack.title.inbox') ?></h1>
    <p class="muted"><?= te('timetrack.inbox.lede', ['n' => (string)count($chats)]) ?></p>
</section>

<?php if (!empty($bulkFlash)): ?>
  <?= BulkActions::flashHtml($bulkFlash) ?>
<?php endif; ?>

<?php if ($chats === []): ?>
    <p class="muted"><?= te('timetrack.inbox.empty') ?></p>
<?php else: ?>
    <?php if ($canEdit): ?>
      <?= BulkActions::beginForm($listId, $path) ?>
      <?= BulkActions::bar($listId) ?>
    <?php endif; ?>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <?php if ($canEdit): ?><?= BulkActions::th($listId) ?><?php endif; ?>
                    <th><?= te('timetrack.field.title') ?></th>
                    <th><?= te('timetrack.field.workspace') ?></th>
                    <th><?= te('timetrack.field.reason') ?></th>
                    <?php if ($canEdit): ?><th><?= te('timetrack.field.project') ?></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($chats as $c):
                    $cid = (int)$c['ID'];
                    $bindFormId = 'tt-inbox-bind-' . $cid;
                    $exclFormId = 'tt-inbox-excl-' . $cid;
                ?>
                    <tr>
                        <?php if ($canEdit): ?><?= BulkActions::td($listId, $cid) ?><?php endif; ?>
                        <td><a href="/timetrack/chats/<?= $cid ?>"><?= e((string)($c['CURRENT_TITLE'] ?: $c['EXTERNAL_CHAT_ID'])) ?></a></td>
                        <td><code><?= e((string)$c['WORKSPACE_PATH']) ?></code></td>
                        <td><span class="tt-badge tt-badge--warn"><?= e((string)$c['REVIEW_REASON']) ?></span></td>
                        <?php if ($canEdit): ?>
                            <td>
                                <div class="tt-inbox-row-actions" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                                    <select name="project_id" form="<?= e($bindFormId) ?>" required aria-label="<?= te('timetrack.field.project') ?>">
                                        <option value=""><?= te('timetrack.field.project') ?></option>
                                        <?php foreach ($projects as $pr): ?>
                                            <option value="<?= (int)$pr['ID'] ?>"><?= e((string)$pr['NAME']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button class="btn-primary btn-sm" type="submit" form="<?= e($bindFormId) ?>"><?= te('timetrack.action.bind') ?></button>
                                    <button class="btn-secondary btn-sm" type="submit" form="<?= e($bindFormId) ?>" name="save_folder_rule" value="1"><?= te('timetrack.action.bind_and_rule') ?></button>
                                    <button class="btn-ghost btn-sm" type="submit" form="<?= e($exclFormId) ?>"><?= te('timetrack.action.exclude') ?></button>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($canEdit): ?>
      <?= BulkActions::endForm($listId) ?>
      <?php foreach ($chats as $c):
          $cid = (int)$c['ID'];
          $bindFormId = 'tt-inbox-bind-' . $cid;
          $exclFormId = 'tt-inbox-excl-' . $cid;
      ?>
        <form id="<?= e($bindFormId) ?>" method="post" action="<?= e($path) ?>" hidden>
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="bind_chat">
          <input type="hidden" name="chat_id" value="<?= $cid ?>">
        </form>
        <form id="<?= e($exclFormId) ?>" method="post" action="<?= e($path) ?>" hidden>
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="exclude_chat">
          <input type="hidden" name="chat_id" value="<?= $cid ?>">
        </form>
      <?php endforeach; ?>
    <?php endif; ?>
<?php endif; ?>
