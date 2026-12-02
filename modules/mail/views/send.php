<?php
declare(strict_types=1);
/** @var array<string,mixed> $item */
$item = is_array($item ?? null) ? $item : [];
$st = (int)($item['status'] ?? 0);
$statusClass = match ($st) {
    1 => 'is-pending',
    2 => 'is-sent',
    3 => 'is-error',
    100 => 'is-draft',
    default => '',
};
$toLabel = (string)($item['to'] ?? '');
if ((string)($item['to_name'] ?? '') !== '') {
    $toLabel = (string)$item['to_name'] . ' <' . $toLabel . '>';
}
$body = trim((string)($item['text'] ?? ''));
if ($body === '' && trim((string)($item['html'] ?? '')) !== '') {
    $body = trim(html_entity_decode(strip_tags((string)$item['html']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}
$mailTab = 'sends';
require __DIR__ . '/_nav.php';
?>
<article class="mail-read">
  <header class="mail-read-head">
    <div class="mail-pill-row">
      <span class="mail-status <?= e($statusClass) ?>"><?= te('mail.sends.status.' . $st) ?></span>
      <span class="muted">#<?= (int)($item['id'] ?? 0) ?></span>
    </div>
    <h2 class="mail-read-subject"><?= e((string)($item['subject'] ?? '')) ?></h2>
    <div class="mail-read-meta">
      <div><strong><?= te('mail.sends.col.to') ?>:</strong> <?= e($toLabel) ?></div>
      <?php if ((string)($item['from'] ?? '') !== ''): ?>
        <div><strong><?= te('mail.sends.col.from') ?>:</strong> <?= e((string)$item['from']) ?></div>
      <?php endif; ?>
      <?php if ((string)($item['operator_name'] ?? '') !== ''): ?>
        <div><strong><?= te('mail.sends.col.operator') ?>:</strong> <?= e((string)$item['operator_name']) ?></div>
      <?php endif; ?>
      <div><strong><?= te('mail.sends.col.dtcreate') ?>:</strong>
        <?= ((int)($item['dtcreate'] ?? 0) > 0) ? e(I18n::formatDate((int)$item['dtcreate'], 'datetime')) : '—' ?>
      </div>
      <div><strong><?= te('mail.sends.col.dtsend') ?>:</strong>
        <?= ((int)($item['dtsend'] ?? 0) > 0) ? e(I18n::formatDate((int)$item['dtsend'], 'datetime')) : '—' ?>
      </div>
      <?php if ((string)($item['status_descr'] ?? '') !== ''): ?>
        <div><?= e((string)$item['status_descr']) ?></div>
      <?php endif; ?>
      <?php if ((string)($item['error'] ?? '') !== ''): ?>
        <div class="flash flash-warn" style="margin:0.35rem 0 0"><?= e((string)$item['error']) ?></div>
      <?php endif; ?>
    </div>
    <div class="mail-read-nav page-actions">
      <a class="btn" href="/mail/sends"><?= te('mail.send.back') ?></a>
      <?php
        $dialogPeer = MailDialogs::normalizePeer((string)($item['to'] ?? ''));
        if ($dialogPeer !== '' && MailDialogs::canUse()):
      ?>
        <a class="btn" href="<?= e(MailDialogs::dialogUrl($dialogPeer)) ?>"><?= te('mail.dialogs.open') ?></a>
      <?php endif; ?>
      <?php if ((int)($item['draft_id'] ?? 0) > 0 && MailAccess::canDraft()): ?>
        <a class="btn" href="/mail/drafts/<?= (int)$item['draft_id'] ?>"><?= te('mail.draft.link') ?></a>
      <?php endif; ?>
      <?php if ($st === 3): ?>
      <form method="post" class="inline-form" onsubmit="return confirm(<?= json_encode(t('mail.bulk.confirm_requeue'), JSON_UNESCAPED_UNICODE) ?>)">
        <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
        <input type="hidden" name="action" value="requeue">
        <button class="btn" type="submit"><?= te('mail.bulk.requeue') ?></button>
      </form>
      <?php endif; ?>
      <form method="post" class="inline-form" onsubmit="return confirm(<?= json_encode(t('mail.sends.confirm_delete'), JSON_UNESCAPED_UNICODE) ?>)">
        <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
        <input type="hidden" name="action" value="delete">
        <button class="btn-danger" type="submit"><?= te('mail.btn.delete') ?></button>
      </form>
    </div>
  </header>
  <pre class="mail-read-body"><?= e($body !== '' ? $body : t('mail.send.empty_body')) ?></pre>
</article>
