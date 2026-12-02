<?php
declare(strict_types=1);
/** @var array<string,mixed> $draft */
/** @var bool $can_submit */
/** @var bool $can_edit */
$draft = is_array($draft ?? null) ? $draft : [];
$id = (int)($draft['id'] ?? 0);
?>
<section class="page-head">
  <p class="lede"><?= te('mail.draft.status.' . (string)($draft['status'] ?? 'draft')) ?></p>
</section>

<?php if (!empty($can_edit)): ?>
<form method="post" class="stack">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <input type="hidden" name="action" value="save">
  <label><?= te('mail.draft.field.to') ?>
    <input name="to" required value="<?= e((string)($draft['to'] ?? '')) ?>">
  </label>
  <label><?= te('mail.draft.field.to_name') ?>
    <input name="to_name" value="<?= e((string)($draft['to_name'] ?? '')) ?>">
  </label>
  <label><?= te('mail.draft.field.cc') ?>
    <input name="cc" value="<?= e((string)($draft['cc'] ?? '')) ?>">
  </label>
  <label><?= te('mail.draft.field.subject') ?>
    <input name="subject" required value="<?= e((string)($draft['subject'] ?? '')) ?>">
  </label>
  <label><?= te('mail.draft.field.text') ?>
    <textarea name="text" rows="12"><?= e((string)($draft['text'] ?? '')) ?></textarea>
  </label>
  <div class="page-actions">
    <button type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>
<?php else: ?>
  <dl class="kv">
    <dt><?= te('mail.draft.field.to') ?></dt><dd><?= e((string)($draft['to'] ?? '')) ?></dd>
    <dt><?= te('mail.draft.field.subject') ?></dt><dd><?= e((string)($draft['subject'] ?? '')) ?></dd>
    <dt><?= te('mail.draft.field.text') ?></dt><dd><pre class="plain"><?= e((string)($draft['text'] ?? '')) ?></pre></dd>
  </dl>
<?php endif; ?>

<div class="page-actions">
  <?php if (!empty($can_submit)): ?>
  <form method="post" style="display:inline">
    <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
    <input type="hidden" name="action" value="submit">
    <button type="submit"><?= te('mail.draft.btn.submit') ?></button>
  </form>
  <?php endif; ?>
  <?php if (in_array((string)($draft['status'] ?? ''), ['draft', 'rejected'], true)): ?>
  <form method="post" style="display:inline" onsubmit="return confirm(<?= json_encode(t('mail.draft.confirm_discard'), JSON_UNESCAPED_UNICODE) ?>)">
    <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
    <input type="hidden" name="action" value="discard">
    <button type="submit" class="danger"><?= te('mail.draft.btn.discard') ?></button>
  </form>
  <?php endif; ?>
  <?php if (!empty($draft['open_url'])): ?>
    <a href="<?= e((string)$draft['open_url']) ?>"><?= te('mail.draft.link') ?></a>
  <?php endif; ?>
  <?php if ((int)($draft['approval_id'] ?? 0) > 0): ?>
    <a href="<?= e(EntityLinks::adminUrl('ai_employees', 'approval', (int)$draft['approval_id']) ?: '#') ?>"><?= te('mail.draft.link_approval') ?></a>
  <?php endif; ?>
</div>
