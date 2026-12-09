<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
?>
<?php if ($items === []): ?>
  <p class="muted"><?= te('social.outbox.empty') ?></p>
<?php else: ?>
  <table class="table">
    <thead>
      <tr>
        <th>ID</th>
        <th><?= te('social.outbox.col.post') ?></th>
        <th><?= te('social.outbox.col.channel') ?></th>
        <th><?= te('social.outbox.col.status') ?></th>
        <th><?= te('social.outbox.col.error') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $o): ?>
        <tr>
          <td><?= (int)$o['id'] ?></td>
          <td><a href="/social/posts/<?= (int)$o['post_id'] ?>">#<?= (int)$o['post_id'] ?></a></td>
          <td>#<?= (int)$o['channel_id'] ?></td>
          <td><?= e((string)$o['delivery_status']) ?></td>
          <td class="muted"><?= e((string)$o['last_error']) ?></td>
          <td>
            <form method="post" class="inline-form"><?= Csrf::field() ?>
              <input type="hidden" name="action" value="retry">
              <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
              <button type="submit" class="btn-secondary"><?= te('social.outbox.retry') ?></button>
            </form>
            <form method="post" class="inline-form"><?= Csrf::field() ?>
              <input type="hidden" name="action" value="mark">
              <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
              <input type="url" name="external_url" placeholder="<?= te('social.outbox.external_url') ?>" size="22">
              <button type="submit" class="btn-primary"><?= te('social.outbox.mark') ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
