<?php
declare(strict_types=1);
/** @var array<string,mixed> $side */
/** @var int $chat_id */
/** @var int $project_id */
/** @var bool $dialog */
$name = static fn (array $c): string => (string)$c['title'] !== '' ? (string)$c['title'] : t('assistant.chats.chat.untitled');
$row = static function (array $c) use ($chat_id, $name): string {
    return '<div class="achats-item' . ((int)$c['id'] === $chat_id ? ' is-active' : '') . '" data-chat="' . e(AssistantChats::menuData($c)) . '">'
        . '<a class="achats-link" href="' . e(AssistantChats::url((int)$c['id'])) . '" title="' . e($name($c)) . '" data-nav-no-ret>'
        . (!empty($c['pinned']) ? '<span class="achats-pin" title="' . te('assistant.chats.side.pinned') . '">📌</span> ' : '') . e($name($c)) . '</a>'
        . '<button type="button" class="achats-icon achats-dots" data-act="menu" aria-haspopup="menu" aria-label="' . te('assistant.chats.head.actions') . '">⋯</button></div>';
};
$today = strtotime('today');
$bucket = static function (array $c) use ($today): string {
    foreach (['today' => 0, 'yesterday' => 1, 'week' => 7, 'month' => 30] as $k => $days) {
        if ((int)$c['dt_update'] >= $today - $days * 86400) {
            return t('assistant.chats.side.' . $k);
        }
    }

    return date('Y', (int)$c['dt_update']);
};
$archived = (bool)$side['archived'];
?>
<div class="achats-shade" data-achats-side></div>
<aside class="achats-side" id="achats-side" aria-label="<?= te('assistant.chats.title') ?>">
  <div class="achats-top">
    <a class="achats-new" href="/assistant" data-nav-no-ret><span aria-hidden="true">＋</span> <?= te('assistant.chats.side.new') ?></a>
    <button type="button" class="achats-icon" data-achats-side title="<?= te('assistant.chats.side.hide') ?>" aria-label="<?= te('assistant.chats.side.hide') ?>"><?= AssistantChats::PANEL_ICON ?></button>
  </div>
  <input class="achats-search" id="achats-search" type="search" placeholder="<?= te('assistant.chats.side.search') ?>" aria-label="<?= te('assistant.chats.side.search') ?>" autocomplete="off">
  <div class="achats-found" id="achats-found" hidden></div>
  <nav class="achats-lists" id="achats-lists">
    <?php if (!$archived): ?>
      <a class="achats-link<?= $dialog ? ' is-active' : '' ?>" href="/assistant?dialog=1" title="<?= te('assistant.chats.side.shared_hint') ?>" data-nav-no-ret><?= te('assistant.chats.side.shared') ?></a>
      <?php if ($side['pinned'] !== []): ?>
        <div class="achats-cap"><?= te('assistant.chats.side.pinned') ?></div>
        <?php foreach ($side['pinned'] as $c): ?><?= $row($c) ?><?php endforeach; ?>
      <?php endif; ?>
      <div class="achats-cap"><?= te('assistant.chats.side.projects') ?>
        <button type="button" class="achats-icon" data-act="project-new" title="<?= te('assistant.chats.js.new_project') ?>" aria-label="<?= te('assistant.chats.js.new_project') ?>">＋</button>
      </div>
      <?php foreach ($side['projects'] as $p): $pid = (int)$p['id']; ?>
        <details class="achats-folder" data-project="<?= e((string)json_encode(['id' => $pid, 'name' => $p['name'], 'instructions' => $p['personal'] ? $p['instructions'] : '', 'isolated' => (bool)$p['isolated']], JSON_UNESCAPED_UNICODE)) ?>"<?= $pid === $project_id ? ' open' : '' ?>>
          <summary><span aria-hidden="true"><?= !empty($p['isolated']) ? '🔒' : '📁' ?></span>
            <span class="achats-folder__name" title="<?= e((string)$p['name']) ?>"><?= e((string)$p['name']) ?></span>
            <a class="achats-icon" href="/assistant?project=<?= $pid ?>" title="<?= te('assistant.chats.project.new_chat') ?>" aria-label="<?= te('assistant.chats.project.new_chat') ?>" data-nav-no-ret>＋</a>
            <?php if ($p['personal']): ?>
              <button type="button" class="achats-icon" data-act="project-edit" title="<?= te('assistant.chats.project.edit') ?>" aria-label="<?= te('assistant.chats.project.edit') ?>">✎</button>
            <?php else: ?>
              <a class="achats-icon" href="/projects/<?= $pid ?>" title="<?= te('assistant.chats.project.edit') ?>" aria-label="<?= te('assistant.chats.project.edit') ?>">✎</a>
            <?php endif; ?>
            <small><?= (int)$p['chats'] ?></small></summary>
          <a class="achats-link achats-more" href="/assistant/memory?p=<?= $pid ?>"><?= te('assistant.memory.project_link') ?></a>
          <?php foreach ($p['items'] as $c): ?><?= $row($c) ?><?php endforeach; ?>
          <?php if ($p['items'] === []): ?><p class="achats-hint"><?= te('assistant.chats.project.no_chats') ?></p><?php endif; ?>
          <?php if ((int)$p['chats'] > count($p['items']) && $pid !== $project_id): ?><a class="achats-link achats-more" href="/assistant?project=<?= $pid ?>" data-act="project-all" data-nav-no-ret><?= te('assistant.chats.side.all') ?></a><?php endif; ?>
        </details>
      <?php endforeach; ?>
      <?php if ($side['projects'] === []): ?><p class="achats-hint"><?= te('assistant.chats.side.no_projects') ?></p><?php endif; ?>
    <?php endif; ?>

    <?php $prev = ''; foreach ($side['chats'] as $c): $b = $archived ? t('assistant.chats.side.archive') : $bucket($c); ?>
      <?php if ($b !== $prev): $prev = $b; ?><div class="achats-cap"><?= e($b) ?></div><?php endif; ?>
      <?= $row($c) ?>
    <?php endforeach; ?>
    <?php if ($side['chats'] === []): ?>
      <div class="achats-cap"><?= te($archived ? 'assistant.chats.side.archive' : 'assistant.chats.title') ?></div>
      <p class="achats-hint"><?= te($archived ? 'assistant.chats.side.no_archive' : 'assistant.chats.side.no_chats') ?></p>
    <?php endif; ?>
    <?php if ($side['more'] && count($side['chats']) === (int)$side['limit']): ?><a class="achats-link achats-more" href="/assistant?all=1<?= $archived ? '&amp;archived=1' : '' ?>" data-nav-no-ret><?= te('assistant.chats.side.all') ?></a><?php endif; ?>
    <a class="achats-link achats-more" href="/assistant<?= $archived ? '' : '?archived=1' ?>" data-nav-no-ret><?= $archived ? te('assistant.chats.side.back') : te('assistant.chats.side.archive') ?></a>
  </nav>
  <a class="achats-link achats-more" href="/assistant/prefs"><?= te('assistant.chats.side.settings') ?></a>
  <div class="achats-resize" id="achats-resize" role="separator" aria-orientation="vertical" tabindex="0" title="<?= te('assistant.chats.side.resize') ?>" aria-label="<?= te('assistant.chats.side.resize') ?>"></div>
</aside>
<dialog class="achats-ctx" id="achats-ctx" role="menu" aria-label="<?= te('assistant.chats.head.actions') ?>"></dialog>
<dialog class="achats-dialog" id="achats-dialog">
  <form method="dialog">
    <label><span id="achats-dialog-label"></span><input id="achats-dialog-input" maxlength="190" autocomplete="off"></label>
    <div class="achats-row"><button class="btn-primary" value="ok"><?= te('assistant.chats.project.save') ?></button>
      <button class="btn-secondary" value="cancel" formnovalidate><?= te('assistant.chats.form.cancel') ?></button></div>
  </form>
</dialog>
<dialog class="achats-dialog" id="achats-project">
  <form method="dialog">
    <h2 id="achats-project-title"></h2>
    <label><?= te('assistant.chats.project.name') ?><input name="name" maxlength="190" autocomplete="off" required></label>
    <label><?= te('assistant.chats.project.instructions') ?><textarea name="instructions" rows="5" maxlength="8000" placeholder="<?= te('assistant.chats.project.instructions_ph') ?>"></textarea></label>
    <label class="achats-check"><input type="checkbox" name="isolated" value="1"> <?= te('assistant.chats.project.isolated') ?></label>
    <div class="achats-row"><button class="btn-primary" value="ok"><?= te('assistant.chats.project.save') ?></button>
      <button class="btn-secondary" value="cancel" formnovalidate><?= te('assistant.chats.form.cancel') ?></button>
      <button class="btn-secondary is-danger" value="delete" formnovalidate><?= te('assistant.chats.project.delete') ?></button></div>
  </form>
</dialog>
