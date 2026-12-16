<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $sources */
/** @var array{id:int,secret:string} $revealSecret */
/** @var string $message */
/** @var string $error */
/** @var bool $schemaReady */
Assets::need('intake');
?>
<section class="page-head">
  <div class="page-head-row">
    <div><p class="lede"><?= te('intake.sources.lede') ?></p></div>
    <div class="page-actions">
      <a class="btn-secondary" href="/intake"><?= te('intake.menu.journal') ?></a>
    </div>
  </div>
</section>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php if (!$schemaReady): ?><div class="flash flash-warn"><?= te('intake.schema_missing') ?></div><?php endif; ?>

<section class="crm-panel">
  <h2><?= te('intake.sources.new') ?></h2>
  <form method="post" class="form-grid">
    <input type="hidden" name="action" value="create">
    <label><?= te('intake.field.code') ?>
      <input name="code" maxlength="64" pattern="[a-z0-9][a-z0-9_\-]*" required placeholder="landing-main">
    </label>
    <label><?= te('intake.field.name') ?>
      <input name="name" maxlength="255">
    </label>
    <button class="btn-primary" type="submit"><?= te('core.common.add') ?></button>
  </form>
</section>

<?php foreach ($sources as $s):
    $sid = (int)$s['id'];
    $hook = (string)$s['hook_url'];
    $curl = "curl -X POST '" . $hook . "' \\\n  -H 'X-Intake-Secret: " . (string)$s['secret'] . "' \\\n  -H 'Content-Type: application/json' \\\n  -d '{\"name\":\"Ivan\",\"phone\":\"+79990000000\",\"utm_source\":\"ads\"}'";
?>
<section class="crm-panel">
  <h2><?= e((string)$s['name']) ?> <small><code><?= e((string)$s['code']) ?></code></small>
    <?php if (!$s['enabled']): ?><span class="muted"> · <?= te('intake.disabled') ?></span><?php endif; ?></h2>
  <?php if ($revealSecret['id'] === $sid && $revealSecret['secret'] !== ''): ?>
    <div class="flash flash-ok"><?= te('intake.secret.reveal') ?>: <code><?= e($revealSecret['secret']) ?></code></div>
  <?php endif; ?>
  <dl class="crm-dl">
    <dt><?= te('intake.field.webhook_url') ?></dt>
    <dd>
      <code><?= e($hook) ?></code>
      <button type="button" class="btn-sm" data-intake-copy="<?= e($hook) ?>" data-intake-copied="<?= te('intake.copied') ?>"><?= te('intake.copy') ?></button>
    </dd>
    <dt><?= te('intake.field.secret') ?></dt>
    <dd>
      <code><?= e((string)$s['secret']) ?></code>
      <button type="button" class="btn-sm" data-intake-copy="<?= e((string)$s['secret']) ?>" data-intake-copied="<?= te('intake.copied') ?>"><?= te('intake.copy') ?></button>
      <span class="muted"><?= te('intake.secret.hint') ?></span>
    </dd>
    <dt><?= te('intake.field.example') ?></dt>
    <dd>
      <pre><code><?= e($curl) ?></code></pre>
      <button type="button" class="btn-sm" data-intake-copy="<?= e($curl) ?>" data-intake-copied="<?= te('intake.copied') ?>"><?= te('intake.copy') ?></button>
    </dd>
    <dt><?= te('intake.col.requests') ?></dt>
    <dd>
      <a href="/intake?source_id=<?= $sid ?>"><?= (int)$s['requests_total'] ?></a>
      <?php if ((int)$s['last_request_at'] > 0): ?>
        <span class="muted">· <?= e(I18n::formatDate((int)$s['last_request_at'], 'datetime')) ?></span>
      <?php endif; ?>
    </dd>
  </dl>
  <form method="post" class="form-grid">
    <input type="hidden" name="action" value="update">
    <input type="hidden" name="id" value="<?= $sid ?>">
    <label><?= te('intake.field.name') ?>
      <input name="name" maxlength="255" value="<?= e((string)$s['name']) ?>">
    </label>
    <label class="check">
      <input type="checkbox" name="enabled" value="1"<?= $s['enabled'] ? ' checked' : '' ?>> <?= te('intake.field.enabled') ?>
    </label>
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </form>
  <div class="crm-inline-actions">
    <form method="post" onsubmit="return confirm(<?= tj('intake.confirm.rotate') ?>)">
      <input type="hidden" name="action" value="rotate"><input type="hidden" name="id" value="<?= $sid ?>">
      <button class="btn-sm" type="submit"><?= te('intake.rotate') ?></button>
    </form>
    <form method="post" onsubmit="return confirm(<?= tj('intake.confirm.delete') ?>)">
      <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $sid ?>">
      <button class="btn-sm btn-danger" type="submit"><?= te('core.common.delete') ?></button>
    </form>
  </div>
</section>
<?php endforeach; ?>
<?php if (!$sources): ?><p class="muted"><?= te('intake.sources.empty') ?></p><?php endif; ?>
