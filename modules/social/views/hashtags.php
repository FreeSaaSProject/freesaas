<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
?>
<form method="post" class="form-grid form-wide" style="margin-bottom:1.5rem">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="create">
  <fieldset>
    <legend><?= te('social.hashtags.add') ?></legend>
    <label><?= te('social.hashtags.field.name') ?>
      <input type="text" name="name" required maxlength="128">
    </label>
    <label><?= te('social.hashtags.field.slug') ?>
      <input type="text" name="slug" maxlength="128">
    </label>
    <label><?= te('social.hashtags.field.notes') ?>
      <textarea name="notes" rows="2"></textarea>
    </label>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('social.hashtags.add') ?></button>
  </div>
</form>

<?php if ($items === []): ?>
  <p class="muted"><?= te('social.hashtags.empty') ?></p>
<?php else: ?>
  <table class="table">
    <thead>
      <tr>
        <th><?= te('social.hashtags.field.name') ?></th>
        <th><?= te('social.hashtags.field.slug') ?></th>
        <th><?= te('social.hashtags.field.notes') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $h): ?>
        <tr>
          <td>#<?= e((string)$h['name']) ?></td>
          <td class="muted"><?= e((string)$h['slug']) ?></td>
          <td class="muted"><?= e((string)$h['notes']) ?></td>
          <td>
            <form method="post" class="inline-form" onsubmit="return confirm(<?= tj('social.confirm.delete') ?>)">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
              <button type="submit" class="btn-danger"><?= te('social.btn.delete') ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
