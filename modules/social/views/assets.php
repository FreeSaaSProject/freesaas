<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
?>
<?php if (Auth::can('social.edit')): ?>
<form method="post" enctype="multipart/form-data" class="form-grid form-wide" style="margin-bottom:1.5rem">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="upload">
  <fieldset>
    <legend><?= te('social.assets.upload') ?></legend>
    <label><?= te('social.assets.field.title') ?>
      <input type="text" name="title" maxlength="255">
    </label>
    <label><?= te('social.assets.upload') ?>
      <input type="file" name="file" accept="video/mp4,video/webm,video/quicktime" required>
    </label>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('social.assets.upload') ?></button>
  </div>
</form>
<?php endif; ?>

<?php if ($items === []): ?>
  <p class="muted"><?= te('social.assets.empty') ?></p>
<?php else: ?>
  <table class="table">
    <thead>
      <tr>
        <th>ID</th>
        <th><?= te('social.assets.field.title') ?></th>
        <th>MIME</th>
        <th><?= te('social.assets.col.bytes') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $a): ?>
        <tr>
          <td><?= (int)$a['id'] ?></td>
          <td><a href="<?= e((string)$a['file_url']) ?>"><?= e((string)$a['title']) ?></a></td>
          <td><?= e((string)$a['mime']) ?></td>
          <td><?= (int)$a['bytes'] ?></td>
          <td>
            <?php if (Auth::can('social.edit')): ?>
              <form method="post" class="inline-form" onsubmit="return confirm(<?= tj('social.confirm.delete') ?>)">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                <button type="submit" class="btn-danger"><?= te('social.assets.delete') ?></button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
