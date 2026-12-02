<?php
declare(strict_types=1);
/** @var array<string,mixed> $message */
$message = is_array($message ?? null) ? $message : [];
?>
<section class="page-head">
  <p class="lede"><?= e((string)($message['subject'] ?? '')) ?></p>
</section>
<dl class="kv">
  <dt><?= te('mail.inbox.col.from') ?></dt>
  <dd><?= e((string)($message['from_name'] ?? '')) ?> &lt;<?= e((string)($message['from'] ?? '')) ?>&gt;</dd>
  <dt><?= te('mail.draft.field.to') ?></dt>
  <dd><?= e((string)($message['to'] ?? '')) ?></dd>
  <dt><?= te('mail.inbox.col.received') ?></dt>
  <dd><?= (int)($message['received_at'] ?? 0) > 0 ? e(date('Y-m-d H:i', (int)$message['received_at'])) : '—' ?></dd>
</dl>
<pre class="plain" style="white-space:pre-wrap"><?= e((string)($message['text'] ?? '')) ?></pre>
<?php if (!empty($message['open_url'])): ?>
  <p><a href="<?= e((string)$message['open_url']) ?>"><?= te('mail.inbox.link') ?></a></p>
<?php endif; ?>
