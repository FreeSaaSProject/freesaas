<?php
declare(strict_types=1);
/** @var array<string,mixed>|null $chat */
/** @var array<string,mixed>|null $project */
/** @var list<array<string,mixed>> $profiles */
/** @var list<array<string,mixed>> $files files of the project */
$cur = (string)($chat['profile'] ?? '');
$title = $chat !== null
    ? ((string)$chat['title'] !== '' ? (string)$chat['title'] : t('assistant.chats.chat.untitled'))
    : (string)($project['name'] ?? t('assistant.chats.side.new'));
?>
<header class="achats-head">
  <button type="button" class="achats-icon achats-burger" data-achats-side title="<?= te('assistant.chats.side.show') ?>" aria-label="<?= te('assistant.chats.side.show') ?>"><?= AssistantChats::PANEL_ICON ?></button>
  <h1 class="achats-title" id="achats-title"><?= e($title) ?></h1>
  <?php if ($profiles !== []): ?>
    <select class="achats-select" id="achats-profile" aria-label="<?= te('assistant.chats.head.model') ?>">
      <?php foreach ($profiles as $p): ?>
        <option value="<?= e($p['id']) ?>"<?= $p['id'] === $cur || ($cur === '' && $p['is_default']) ? ' selected' : '' ?>><?= e($p['label']) ?> · <?= $p['external'] ? te('assistant.chats.head.external') : te('assistant.chats.head.local') ?></option>
      <?php endforeach; ?>
    </select>
  <?php endif; ?>
  <span id="achats-menu"<?= $chat === null ? ' hidden' : ' data-chat="' . e(AssistantChats::menuData($chat)) . '"' ?>>
    <button type="button" class="achats-icon" data-act="menu" aria-haspopup="menu" title="<?= te('assistant.chats.head.actions') ?>" aria-label="<?= te('assistant.chats.head.actions') ?>">⋯</button>
  </span>
</header>
<?php if ($profiles === []): ?>
  <p class="achats-warn"><?= te('assistant.chats.hello.no_model') ?> <a href="/llm/tokens"><?= te('assistant.chats.hello.no_model_link') ?></a></p>
<?php endif; ?>
<?php if ($chat === null): ?>
  <div class="achats-hello" id="achats-hello">
    <h2><?= $project !== null ? te('assistant.chats.project.hello', ['name' => (string)$project['name']]) : te('assistant.chats.hello.title') ?></h2>
    <p><?= $project !== null ? te('assistant.chats.project.empty') : te('assistant.chats.hello.text') ?></p>
  </div>
  <?php if ($files !== []): ?>
    <details class="achats-pfiles" open>
      <summary><?= te('assistant.chats.project.files') ?>: <?= count($files) ?></summary>
      <?= View::capture('_files', ['files' => $files], 'assistant') ?>
    </details>
  <?php endif; ?>
<?php endif; ?>
