<?php
declare(strict_types=1);
/** @var array<string,mixed> $row */
/** @var string $error */
/** @var array<string,mixed>|null $preview */
?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<form method="post" class="form-grid form-wide">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <label><?= te('notify.rule.name') ?>
    <input type="text" name="name" required value="<?= e((string)$row['name']) ?>">
  </label>
  <label><?= te('notify.templates.descr') ?>
    <input type="text" name="descr" value="<?= e((string)($row['descr'] ?? '')) ?>">
  </label>
  <label class="check"><input type="checkbox" name="enabled" value="1"<?= !empty($row['enabled']) ? ' checked' : '' ?>> <?= te('notify.rule.enabled') ?></label>
  <label><?= te('notify.templates.subject') ?>
    <input type="text" name="subject" value="<?= e((string)($row['subject'] ?? '')) ?>">
  </label>
  <label><?= te('notify.channel.bot') ?>
    <textarea name="text_bot" rows="4"><?= e((string)($row['text_bot'] ?? '')) ?></textarea>
  </label>
  <label><?= te('notify.channel.email') ?>
    <textarea name="text_email" rows="4"><?= e((string)($row['text_email'] ?? '')) ?></textarea>
  </label>
  <label><?= te('notify.channel.sms') ?>
    <textarea name="text_sms" rows="3"><?= e((string)($row['text_sms'] ?? '')) ?></textarea>
  </label>
  <p class="muted"><?= te('notify.templates.sms_hint') ?></p>
  <div class="page-actions">
    <button class="btn-primary" type="submit" name="action" value="save"><?= te('core.common.save') ?></button>
    <button class="btn-secondary" type="submit" name="action" value="preview"><?= te('notify.templates.preview') ?></button>
    <a class="btn-ghost" href="/notify/templates"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<?php if (is_array($preview)): ?>
  <section>
    <h2><?= te('notify.templates.preview') ?></h2>
    <pre><?= e((string)($preview['bot'] ?? '')) ?></pre>
    <p><?= te('notify.templates.sms_len', ['chars' => (string)($preview['sms']['chars'] ?? 0), 'segments' => (string)($preview['sms']['segments'] ?? 1)]) ?></p>
  </section>
<?php endif; ?>
