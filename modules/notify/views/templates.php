<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var string $message */
/** @var string $error */
?>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<div class="page-actions">
  <a class="btn-primary" href="/notify/templates/new"><?= te('notify.templates.new') ?></a>
</div>
<?php if ($items === []): ?>
  <p class="muted"><?= te('notify.templates.empty') ?></p>
<?php else: ?>
<table class="data-table">
  <thead><tr><th><?= te('notify.col.name') ?></th><th><?= te('notify.col.enabled') ?></th><th></th></tr></thead>
  <tbody>
  <?php foreach ($items as $r): ?>
    <tr>
      <td><a href="/notify/templates/<?= (int)$r['id'] ?>/edit"><?= e((string)$r['name']) ?></a></td>
      <td><?= !empty($r['enabled']) ? te('core.common.on') : te('core.common.off') ?></td>
      <td>
        <form method="post" class="inline-form" onsubmit="return confirm(<?= tj('notify.templates.confirm_delete') ?>)">
          <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <button class="btn-ghost btn-sm" type="submit"><?= te('core.common.delete') ?></button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
