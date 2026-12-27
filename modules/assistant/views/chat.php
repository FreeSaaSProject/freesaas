<?php
declare(strict_types=1);
/** @var list<array{id:string,side_effect:string,description:string}> $tools */
/** @var array<string,string> $i18n */
/** @var list<array{role:string,content:string}> $history */
/** @var string $admin_base */
/** @var string $seed_q */
/** @var array<string,string> $menu_labels */
$tools = is_array($tools ?? null) ? $tools : [];
$i18n = is_array($i18n ?? null) ? $i18n : [];
$history = is_array($history ?? null) ? $history : [];
$admin_base = isset($admin_base) ? (string)$admin_base : '';
$seed_q = isset($seed_q) ? (string)$seed_q : '';
$menu_labels = is_array($menu_labels ?? null) ? $menu_labels : [];
$historyJson = json_encode($history, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($historyJson === false) {
    $historyJson = '[]';
}
$menuLabelsJson = json_encode($menu_labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($menuLabelsJson === false) {
    $menuLabelsJson = '{}';
}
$chats = is_array($chats ?? null) ? $chats : null;
$separate = $chats !== null && !$chats['dialog'];
?>
<?php if ($chats !== null): ?>
<div class="achats<?= $separate ? '' : ' achats--dialog' ?><?= $chats['collapsed'] ? ' is-collapsed' : '' ?>" id="achats"<?= $chats['width'] > 0 ? ' style="--achats-w: ' . (int)$chats['width'] . 'px"' : '' ?> data-chat="<?= (int)$chats['chat_id'] ?>" data-project="<?= (int)$chats['project_id'] ?>" data-separate="<?= $separate ? 1 : 0 ?>" data-i18n="<?= e((string)json_encode($chats['js'], JSON_UNESCAPED_UNICODE)) ?>">
<?= View::capture('_chats_side', $chats, 'assistant') ?>
<?php endif; ?>
<div class="assistant-shell">
  <?php if ($separate): ?><?= View::capture('_chats_head', $chats, 'assistant') ?><?php else: ?>
  <header class="assistant-shell__head">
    <?php if ($chats !== null): ?><button type="button" class="achats-icon achats-burger" data-achats-side title="<?= te('assistant.chats.side.show') ?>" aria-label="<?= te('assistant.chats.side.show') ?>"><?= AssistantChats::PANEL_ICON ?></button><?php endif; ?>
    <div class="assistant-shell__titles">
      <h1 class="assistant-shell__title"><?= e(AssistantConfig::t('assistant.chat.title')) ?></h1>
      <p class="assistant-shell__lede"><?= e(AssistantConfig::t('assistant.chat.lede')) ?></p>
    </div>
    <button type="button" class="btn-secondary assistant-shell__clear" id="assistant-chat-clear"><?= te('assistant.chat.clear') ?></button>
  </header>
  <?php endif; ?>

  <div class="assistant-chat assistant-chat--full" id="assistant-chat"
       data-chat-url="/assistant/chat"
       data-confirm-url="/assistant/confirm"
       data-clear-url="/assistant/clear"
       data-feedback-url="/assistant/feedback"
       data-admin-base="<?= e($admin_base) ?>"
       data-seed-q="<?= e($seed_q) ?>"
       data-history="<?= e($historyJson) ?>"
       data-menu-labels="<?= e($menuLabelsJson) ?>"
       data-i18n="<?= e(json_encode($i18n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}') ?>">
    <div class="assistant-chat__log" id="assistant-chat-log" aria-live="polite"></div>
    <?php if ($separate): ?><div class="achats-drop" aria-hidden="true"><?= te('assistant.chats.attach_drop') ?></div><?php endif; ?>
    <form class="assistant-chat__form" id="assistant-chat-form">
      <?php if ($separate && !empty($chats['attach'])): ?>
      <div class="achats-attached" id="assistant-chat-attached" hidden></div>
      <input type="file" id="assistant-chat-files" accept="image/jpeg,image/png,image/webp,image/gif,application/pdf" multiple hidden>
      <button type="button" class="btn-secondary achats-clip" id="assistant-chat-attach" data-max="<?= (int)$chats['attach']['max'] ?>" data-i18n="<?= e((string)json_encode($chats['attach'], JSON_UNESCAPED_UNICODE)) ?>" title="<?= te('assistant.chats.attach') ?>" aria-label="<?= te('assistant.chats.attach') ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5 12.5 20a5.5 5.5 0 0 1-7.8-7.8l8.5-8.5a3.7 3.7 0 0 1 5.2 5.2L10 17.4a1.8 1.8 0 0 1-2.6-2.6l7.8-7.8"/></svg>
      </button>
      <?php endif; ?>
      <label class="sr-only" for="assistant-chat-input"><?= te('assistant.chat.placeholder') ?></label>
      <textarea id="assistant-chat-input" name="message" rows="1"
                placeholder="<?= te('assistant.chat.placeholder') ?>" required></textarea>
      <?php if (!empty($voice)): ?>
      <button type="button" class="btn-secondary assistant-mic-cancel" id="assistant-chat-mic-cancel" aria-label="<?= te('assistant.chats.form.cancel') ?>" title="<?= te('assistant.chats.form.cancel') ?>" hidden>✕</button>
      <button type="button" class="btn-secondary assistant-mic" id="assistant-chat-mic" data-i18n="<?= e((string)json_encode($voice, JSON_UNESCAPED_UNICODE)) ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M12 15a3 3 0 0 0 3-3V6a3 3 0 0 0-6 0v6a3 3 0 0 0 3 3zm5-3a5 5 0 0 1-10 0H5a7 7 0 0 0 6 6.92V22h2v-3.08A7 7 0 0 0 19 12h-2z"/></svg>
      </button>
      <?php endif; ?>
      <button type="submit" class="btn-primary" id="assistant-chat-send"><?= te('assistant.chat.send') ?></button>
    </form>
  </div>

  <div class="assistant-fb-modal" id="assistant-fb-modal" hidden>
    <div class="assistant-fb-modal__backdrop" data-fb-close></div>
    <div class="assistant-fb-modal__panel" role="dialog" aria-modal="true" aria-labelledby="assistant-fb-title">
      <div class="assistant-fb-modal__head">
        <h2 id="assistant-fb-title"><?= te('assistant.feedback.share_title') ?></h2>
        <button type="button" class="assistant-fb-modal__x" data-fb-close aria-label="<?= te('assistant.feedback.close') ?>">×</button>
      </div>
      <div class="assistant-fb-modal__chips" id="assistant-fb-chips"></div>
      <label class="sr-only" for="assistant-fb-comment"><?= te('assistant.feedback.details_ph') ?></label>
      <textarea id="assistant-fb-comment" class="assistant-fb-modal__comment" rows="4"
                placeholder="<?= te('assistant.feedback.details_ph') ?>"></textarea>
      <div class="assistant-fb-modal__actions">
        <button type="button" class="btn-secondary" data-fb-close><?= te('assistant.feedback.cancel') ?></button>
        <button type="button" class="btn-primary" id="assistant-fb-submit"><?= te('assistant.feedback.submit') ?></button>
      </div>
    </div>
  </div>

  <?php if ($separate): ?>
  <?php elseif ($tools !== []): ?>
  <details class="assistant-tools muted">
    <summary><?= e((string)count($tools)) ?> tools</summary>
    <ul>
      <?php foreach ($tools as $op): ?>
        <li>
          <code><?= e((string)$op['id']) ?></code>
          <span class="pill"><?= e((string)$op['side_effect']) ?></span>
          — <?= e((string)$op['description']) ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </details>
  <?php else: ?>
    <p class="muted assistant-tools-empty"><?= te('assistant.err.tools') ?></p>
  <?php endif; ?>
</div>
<?php if ($chats !== null): ?>
</div>
<?php endif; ?>
