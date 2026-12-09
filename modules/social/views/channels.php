<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
?>
<div class="page-actions">
  <a class="btn-primary" href="/social/channels/new"><?= te('social.channels.new') ?></a>
</div>
<?php if ($items === []): ?>
  <p class="muted">—</p>
<?php else: ?>
  <table class="table">
    <thead>
      <tr>
        <th><?= te('social.channels.field.name') ?></th>
        <th><?= te('social.channels.field.driver') ?></th>
        <th><?= te('social.channels.field.locale') ?></th>
        <th><?= te('social.channels.field.approval_mode') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $ch): ?>
        <tr>
          <td><?= e((string)$ch['name']) ?></td>
          <td><?= e((string)$ch['driver']) ?></td>
          <td><?= e((string)$ch['locale']) ?></td>
          <td><?= e((string)$ch['approval_mode']) ?></td>
          <td>
            <a class="btn-secondary" href="/social/channels/<?= (int)$ch['id'] ?>/edit"><?= te('social.btn.edit') ?></a>
            <span class="muted"><?= !empty($ch['secrets_configured']) ? te('social.channels.secrets_set') : te('social.channels.secrets_missing') ?></span>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
