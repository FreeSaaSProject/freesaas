<?php
declare(strict_types=1);
/** @var array<string,mixed> $row */
/** @var list<array<string,mixed>> $outbox */
/** @var list<array<string,mixed>> $channels */
?>
<div class="page-actions">
  <?php if (Auth::can('social.edit')): ?>
    <a class="btn-secondary" href="/social/posts/<?= (int)$row['id'] ?>/edit"><?= te('social.btn.edit') ?></a>
  <?php endif; ?>
  <?php if ((int)$row['material_id'] > 0): ?>
    <a class="btn-secondary" href="/social/materials/<?= (int)$row['material_id'] ?>"><?= te('social.post.field.material') ?> #<?= (int)$row['material_id'] ?></a>
  <?php endif; ?>
</div>

<p class="muted">
  <?= e((string)$row['locale']) ?> · <?= te('social.format.' . (string)$row['format']) ?> · <?= te('social.status.' . (string)$row['content_status']) ?>
  · <?= e((string)($row['channel_name'] ?? '')) ?>
  <?php if ((int)$row['publish_at'] > 0): ?>
    · <?= e(date('Y-m-d H:i', (int)$row['publish_at'])) ?> <?= e((string)$row['timezone']) ?>
  <?php endif; ?>
</p>

<?php if (trim((string)$row['body']) !== ''): ?>
  <div class="prose"><?= e_nl((string)$row['body']) ?></div>
<?php endif; ?>

<div class="page-actions" style="margin-top:1rem">
  <a class="btn-secondary" href="/social/posts/<?= (int)$row['id'] ?>/preview"><?= te('social.preview.button') ?></a>
  <?php if (Auth::can('social.approve')): ?>
    <form method="post" class="inline-form"><?= Csrf::field() ?><input type="hidden" name="action" value="approve"><button type="submit" class="btn-primary"><?= te('social.post.actions.approve') ?></button></form>
  <?php endif; ?>
  <?php if (Auth::can('social.publish')): ?>
    <form method="post" class="inline-form"><?= Csrf::field() ?><input type="hidden" name="action" value="schedule"><button type="submit" class="btn-secondary"><?= te('social.post.actions.schedule') ?></button></form>
    <?php if ((string)($row['content_status'] ?? '') === 'scheduled'): ?>
      <form method="post" class="inline-form"><?= Csrf::field() ?><input type="hidden" name="action" value="unschedule"><button type="submit" class="btn-secondary"><?= te('social.post.actions.unschedule') ?></button></form>
    <?php endif; ?>
    <form method="post" class="inline-form"><?= Csrf::field() ?><input type="hidden" name="action" value="publish_now"><button type="submit" class="btn-primary"><?= te('social.post.actions.publish_now') ?></button></form>
  <?php endif; ?>
</div>

<?php if (Auth::can('social.edit')): ?>
<form method="post" class="form-grid form-wide" style="margin-top:1.5rem">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="adapt">
  <fieldset>
    <legend><?= te('social.post.actions.adapt') ?></legend>
    <label><?= te('social.post.field.locale') ?>
      <input type="text" name="locale" maxlength="16" value="<?= e((string)$row['locale']) ?>">
    </label>
    <label><?= te('social.post.field.channel') ?>
      <select name="channel_id">
        <?php foreach ($channels as $ch): ?>
          <option value="<?= (int)$ch['id'] ?>"><?= e((string)$ch['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-secondary"><?= te('social.post.actions.adapt') ?></button>
  </div>
</form>
<?php endif; ?>

<h2><?= te('social.post.outbox') ?></h2>
<?php if ($outbox === []): ?>
  <p class="muted">—</p>
<?php else: ?>
  <table class="table">
    <thead>
      <tr>
        <th>ID</th>
        <th><?= te('social.outbox.col.status') ?></th>
        <th><?= te('social.outbox.external_url') ?></th>
        <th><?= te('social.outbox.col.error') ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($outbox as $o): ?>
        <tr>
          <td>#<?= (int)$o['id'] ?></td>
          <td><?= e((string)$o['delivery_status']) ?></td>
          <td><?php if ((string)$o['external_url'] !== ''): ?><a href="<?= e((string)$o['external_url']) ?>"><?= e((string)$o['external_url']) ?></a><?php else: ?>—<?php endif; ?></td>
          <td class="muted"><?= e((string)$o['last_error']) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
