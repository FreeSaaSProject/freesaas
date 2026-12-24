<?php
declare(strict_types=1);
/** @var int $hostId */
/** @var array<int,string> $hosts */
/** @var list<array<string,mixed>> $goals */
/** @var bool $canEdit */
/** @var string $error */
?>
<section class="page-head">
  <h1><?= te('webanalytics.menu.goals') ?></h1>
</section>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form class="filters" method="get" action="/webanalytics/goals">
  <select name="host_id">
    <?php foreach ($hosts as $id => $label): ?>
      <option value="<?= (int)$id ?>"<?= (int)$id === $hostId ? ' selected' : '' ?>><?= e($label) ?></option>
    <?php endforeach; ?>
  </select>
  <button class="btn-secondary" type="submit"><?= te('webanalytics.filter.apply') ?></button>
</form>

<?php if ($canEdit && $hostId > 0): ?>
<form method="post" class="form-grid">
  <input type="hidden" name="host_id" value="<?= (int)$hostId ?>">
  <input type="hidden" name="action" value="save_goal">
  <label><?= te('webanalytics.goals.name') ?>
    <input name="name" maxlength="64" required>
  </label>
  <label class="check"><input type="checkbox" name="enabled" value="1" checked> <?= te('webanalytics.goals.enabled') ?></label>
  <div class="page-actions"><button class="btn-primary" type="submit"><?= te('core.common.save') ?></button></div>
</form>
<?php endif; ?>

<table class="data">
  <thead><tr><th><?= te('webanalytics.goals.name') ?></th><th><?= te('webanalytics.goals.enabled') ?></th><th></th></tr></thead>
  <tbody>
  <?php foreach ($goals as $g): ?>
    <tr>
      <td><code><?= e((string)$g['name']) ?></code></td>
      <td><?= !empty($g['enabled']) ? te('core.common.on') : te('core.common.off') ?></td>
      <td>
        <?php if ($canEdit): ?>
        <form method="post">
          <input type="hidden" name="host_id" value="<?= (int)$hostId ?>">
          <input type="hidden" name="action" value="delete_goal">
          <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
          <button class="btn-secondary" type="submit"><?= te('core.common.delete') ?></button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$goals): ?>
    <tr><td colspan="3" class="muted"><?= te('webanalytics.goals.empty') ?></td></tr>
  <?php endif; ?>
  </tbody>
</table>
