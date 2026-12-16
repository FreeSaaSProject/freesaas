<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var array<string,mixed>|null $edit */
/** @var array<int,string> $stageOptions */
/** @var bool $flagOn */
/** @var list<string> $activityKinds */
/** @var bool $schemaReady */
/** @var string $message */
/** @var string $error */
$cfg = is_array($edit['config'] ?? null) ? $edit['config'] : [];
$curKind = (string)($edit['action_kind'] ?? 'create_activity');
?>
<section class="page-head">
  <div class="page-head-row">
    <div><p class="lede"><?= te('crm.robots.lede') ?></p></div>
  </div>
</section>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php if (!$flagOn): ?><div class="flash flash-warn"><?= te('crm.robots.off_hint') ?> <a href="/crm/settings"><?= te('crm.menu.settings') ?></a></div><?php endif; ?>
<?php if (!$schemaReady): ?><div class="flash flash-warn"><?= te('crm.robots.schema_missing') ?></div><?php endif; ?>

<section class="crm-panel">
  <h2><?= $edit ? te('crm.robots.edit') : te('crm.robots.new') ?></h2>
  <form method="post" class="form-grid" action="/crm/robots">
    <input type="hidden" name="action" value="<?= $edit ? 'update' : 'create' ?>">
    <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>
    <label><?= te('crm.robots.col.stage') ?>
      <select name="stage_id" required>
        <?php foreach ($stageOptions as $sid => $label): ?>
          <option value="<?= (int)$sid ?>"<?= (int)($edit['stage_id'] ?? 0) === (int)$sid ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('crm.robots.col.action') ?>
      <select name="action_kind">
        <?php foreach (CrmRobotsRepository::KINDS as $k): ?>
          <option value="<?= e($k) ?>"<?= $curKind === $k ? ' selected' : '' ?>><?= te('crm.robots.kind.' . $k) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('crm.robots.field.activity_kind') ?>
      <select name="activity_kind">
        <?php foreach ($activityKinds as $ak): ?>
          <option value="<?= e($ak) ?>"<?= (string)($cfg['activity_kind'] ?? 'task') === $ak ? ' selected' : '' ?>><?= te('crm.activity.kind.' . $ak) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('crm.robots.field.title') ?>
      <input name="title" maxlength="255" value="<?= e((string)($cfg['title'] ?? '')) ?>">
    </label>
    <label><?= te('crm.robots.field.due_hours') ?>
      <input name="due_hours" type="number" min="1" max="8760" value="<?= (int)($cfg['due_hours'] ?? 24) ?>">
    </label>
    <label class="crm-span-2"><?= te('crm.robots.field.body') ?>
      <textarea name="body" rows="2" maxlength="2000"><?= e((string)($cfg['body'] ?? '')) ?></textarea>
    </label>
    <label class="crm-span-2"><?= te('crm.robots.field.message') ?>
      <textarea name="message" rows="2" maxlength="1000"><?= e((string)($cfg['message'] ?? '')) ?></textarea>
    </label>
    <label class="check">
      <input type="checkbox" name="enabled" value="1"<?= !$edit || !empty($edit['enabled']) ? ' checked' : '' ?>> <?= te('crm.robots.col.enabled') ?>
    </label>
    <p class="muted crm-span-2"><?= te('crm.robots.placeholders') ?></p>
    <div class="page-actions">
      <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
      <?php if ($edit): ?><a class="btn-secondary" href="/crm/robots"><?= te('core.common.cancel') ?></a><?php endif; ?>
    </div>
  </form>
</section>

<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th>ID</th>
        <th><?= te('crm.robots.col.stage') ?></th>
        <th><?= te('crm.robots.col.action') ?></th>
        <th><?= te('crm.robots.col.config') ?></th>
        <th><?= te('crm.robots.col.enabled') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $r):
        $c = $r['config'];
        $k = (string)$r['action_kind'];
        $summary = $k === 'create_activity'
            ? t('crm.activity.kind.' . (string)($c['activity_kind'] ?? 'task')) . ' · ' . (string)($c['title'] ?? '') . ' · +' . (int)($c['due_hours'] ?? 24) . 'h'
            : ($k === 'add_note' ? (string)($c['body'] ?? '') : (string)($c['message'] ?? ''));
    ?>
      <tr<?= empty($r['enabled']) ? ' class="is-disabled"' : '' ?>>
        <td class="muted"><?= (int)$r['id'] ?></td>
        <td><?= e((string)($r['pipeline_name'] ?? '')) ?> · <?= e((string)($r['stage_name'] ?? '')) ?></td>
        <td><?= te('crm.robots.kind.' . $k) ?></td>
        <td class="muted"><?= e($summary) ?></td>
        <td><?= !empty($r['enabled']) ? te('core.common.yes') : te('core.common.no') ?></td>
        <td class="crm-inline-actions">
          <a class="btn-sm" href="/crm/robots?edit=<?= (int)$r['id'] ?>"><?= te('core.common.edit') ?></a>
          <form method="post" action="/crm/robots"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <button class="btn-sm" type="submit"><?= !empty($r['enabled']) ? te('crm.robots.disable') : te('crm.robots.enable') ?></button></form>
          <form method="post" action="/crm/robots" onsubmit="return confirm(<?= tj('crm.robots.confirm_delete') ?>)"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <button class="btn-sm" type="submit"><?= te('core.common.delete') ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$items): ?>
      <tr><td colspan="6" class="muted"><?= te('crm.robots.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
