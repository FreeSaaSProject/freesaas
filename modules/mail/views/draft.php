<?php
declare(strict_types=1);
/** @var array<string,mixed> $draft */
/** @var bool $can_submit */
/** @var bool $can_edit */
/** @var string $employeeLabel */
$draft = is_array($draft ?? null) ? $draft : [];
$id = (int)($draft['id'] ?? 0);
$st = (string)($draft['status'] ?? 'draft');
$statusClass = match ($st) {
    'pending_approval' => 'is-pending',
    'sent', 'approved' => 'is-sent',
    'rejected' => 'is-rejected',
    default => 'is-draft',
};
$employeeLabel = (string)($employeeLabel ?? '');
$mailTab = 'drafts';
require __DIR__ . '/_nav.php';
?>
<section class="page-head">
  <div class="mail-pill-row">
    <span class="mail-status <?= e($statusClass) ?>"><?= te('mail.draft.status.' . $st) ?></span>
    <span class="muted">#<?= $id ?></span>
  </div>
</section>

<div class="mail-draft-layout<?= empty($can_edit) ? ' is-split' : '' ?>">
  <div>
    <?php if (!empty($can_edit)): ?>
    <form method="post" class="form-grid">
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
        <textarea name="text" rows="14"><?= e((string)($draft['text'] ?? '')) ?></textarea>
      </label>
      <div class="page-actions">
        <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
      </div>
    </form>
    <?php else: ?>
    <article class="mail-read">
      <header class="mail-read-head">
        <h2 class="mail-read-subject"><?= e((string)($draft['subject'] ?? '')) ?></h2>
        <div class="mail-read-meta">
          <div><strong><?= te('mail.draft.field.to') ?>:</strong> <?= e((string)($draft['to'] ?? '')) ?></div>
          <?php if ((string)($draft['cc'] ?? '') !== ''): ?>
            <div><strong><?= te('mail.draft.field.cc') ?>:</strong> <?= e((string)$draft['cc']) ?></div>
          <?php endif; ?>
        </div>
      </header>
      <pre class="mail-read-body"><?= e((string)($draft['text'] ?? '')) ?></pre>
    </article>
    <?php endif; ?>

    <div class="page-actions" style="margin-top:1rem">
      <?php if (!empty($can_submit)): ?>
      <form method="post" class="inline-form">
        <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
        <input type="hidden" name="action" value="submit">
        <button class="btn-primary" type="submit"><?= te('mail.draft.btn.submit') ?></button>
      </form>
      <?php endif; ?>
      <?php if (in_array($st, ['draft', 'rejected'], true)): ?>
      <form method="post" class="inline-form" onsubmit="return confirm(<?= json_encode(t('mail.draft.confirm_discard'), JSON_UNESCAPED_UNICODE) ?>)">
        <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
        <input type="hidden" name="action" value="discard">
        <button class="btn-danger" type="submit"><?= te('mail.draft.btn.discard') ?></button>
      </form>
      <?php endif; ?>
      <?php if ((int)($draft['send_id'] ?? 0) > 0 && MailUi::canViewSends()): ?>
        <a class="btn" href="/mail/sends/<?= (int)$draft['send_id'] ?>"><?= te('mail.draft.link_send') ?></a>
      <?php endif; ?>
      <?php if ((int)($draft['approval_id'] ?? 0) > 0): ?>
        <?php
          $approvalUrl = class_exists('EntityLinks', false)
              ? (EntityLinks::adminUrl('ai_employees', 'approval', (int)$draft['approval_id']) ?: '')
              : '';
        ?>
        <?php if ($approvalUrl !== ''): ?>
        <a class="btn" href="<?= e($approvalUrl) ?>"><?= te('mail.draft.link_approval') ?></a>
        <?php endif; ?>
      <?php endif; ?>
      <a class="btn" href="/mail/drafts"><?= te('mail.draft.back') ?></a>
    </div>
  </div>

  <aside class="mail-side-card">
    <h3><?= te('mail.draft.meta_title') ?></h3>
    <dl class="kv">
      <?php if ($employeeLabel !== ''): ?>
        <dt><?= te('mail.filter.employee') ?></dt>
        <dd><?= e($employeeLabel) ?></dd>
      <?php endif; ?>
      <dt><?= te('mail.drafts.col.updated') ?></dt>
      <dd><?= (int)($draft['updated_at'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$draft['updated_at'])) : '—' ?></dd>
      <?php if ((int)($draft['send_id'] ?? 0) > 0): ?>
        <dt><?= te('mail.draft.field.send_id') ?></dt>
        <dd>#<?= (int)$draft['send_id'] ?></dd>
      <?php endif; ?>
      <?php if ((int)($draft['approval_id'] ?? 0) > 0): ?>
        <dt><?= te('mail.draft.field.approval_id') ?></dt>
        <dd>#<?= (int)$draft['approval_id'] ?></dd>
      <?php endif; ?>
    </dl>
  </aside>
</div>
