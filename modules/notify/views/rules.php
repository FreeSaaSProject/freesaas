<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var list<array<string,mixed>> $rules */
/** @var list<array<string,mixed>> $scenarios */
$fresh = array_filter($scenarios, static fn ($s) => $s['added'] < $s['total']);
$chats = NotifyPick::chats();
$staff = NotifyPick::staff();
?>
<section class="page-head">
  <p class="lede"><?= te('notify.rules.lede') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<div class="page-actions">
  <a class="btn-primary" href="/notify/rules/new"><?= te('notify.rules.new') ?></a>
  <a class="btn-ghost" href="/notify/templates"><?= te('notify.menu.templates') ?></a>
  <a class="btn-ghost" href="/notify/send"><?= te('notify.menu.send') ?></a>
</div>

<?php if ($rules === []): ?>
  <p class="muted"><?= te('notify.rules.empty') ?></p>
<?php else: ?>
<table class="data">
  <thead>
    <tr>
      <th><?= te('notify.rules.col.what') ?></th>
      <th><?= te('notify.col.enabled') ?></th>
      <th></th>
    </tr>
  </thead>
  <tbody>
  <?php $module = null; foreach ($rules as $r):
      $lines = NotifyText::describe($r);
      $label = NotifyText::ruleName($r);
      if ($lines !== [] && $label === NotifyText::autoName($r)) {
          // A name made from the event and the recipient would only repeat the lines below it.
          $label = NotifyText::event((string)$r['event']);
          $lines['when'] = NotifyText::times((array)$r['stages']);
      }
      $def = NotifyCatalog::get((string)$r['event']);
      $group = $def !== null ? t($def['module'] . '.module.name') : (string)$r['event'];
      if ($group !== $module): $module = $group; ?>
    <tr><th colspan="3" scope="colgroup"><?= e($group) ?></th></tr>
  <?php endif; ?>
    <tr<?= $r['enabled'] ? '' : ' class="is-disabled"' ?>>
      <td>
        <a class="nf-rule-name" href="/notify/rules/<?= (int)$r['id'] ?>/edit"><?= e($label) ?></a>
        <?php if ($lines === []): ?>
          <div class="muted"><?= te('notify.rules.no_event', ['event' => (string)$r['event']]) ?></div>
        <?php else: require base_path('modules/notify/views/_rule_summary.php'); endif; ?>
      </td>
      <td>
        <form method="post" class="inline-form">
          <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
          <input type="hidden" name="action" value="toggle">
          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <label class="check"><input type="checkbox" name="enabled" value="1"<?= $r['enabled'] ? ' checked' : '' ?> onchange="this.form.submit()"> <?= $r['enabled'] ? te('core.common.on') : te('core.common.off') ?></label>
        </form>
      </td>
      <td><div class="notify-row-actions">
        <a class="btn-ghost btn-sm" href="/notify/rules/<?= (int)$r['id'] ?>/test"><?= te('notify.rules.test') ?></a>
        <form method="post" class="inline-form" onsubmit="return confirm(<?= tj('notify.rules.confirm_delete') ?>)">
          <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <button class="btn-ghost btn-sm" type="submit"><?= te('core.common.delete') ?></button>
        </form>
      </div></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>

<?php if ($scenarios !== []): ?>
<details class="nf-scenarios"<?= $rules === [] ? ' open' : '' ?>>
  <summary><?= te('notify.scenarios.title', ['n' => (string)count($fresh)]) ?></summary>
  <p class="muted"><?= te('notify.scenarios.lede') ?></p>
  <div class="nf-cards">
  <?php foreach ($scenarios as $s): $all = $s['added'] >= $s['total']; ?>
    <form method="post" class="nf-card">
      <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
      <input type="hidden" name="action" value="<?= e($s['action']) ?>">
      <input type="hidden" name="<?= $s['action'] === 'apply_shipped' ? 'recipe' : 'pack' ?>" value="<?= e($s['id']) ?>">
      <h3><?= e($s['title']) ?></h3>
      <?php if ($s['text'] !== ''): ?><p class="muted"><?= e($s['text']) ?></p><?php endif; ?>
      <?php foreach ($s['does'] as $lines): require base_path('modules/notify/views/_rule_summary.php'); endforeach; ?>
      <?php if ($all): ?>
        <p><span class="pill ok"><?= te('notify.scenarios.added') ?></span></p>
      <?php else: ?>
        <?php if ($s['similar'] !== []): ?>
          <p class="muted"><?= te('notify.scenarios.similar', ['names' => implode('; ', array_unique($s['similar']))]) ?></p>
        <?php endif; ?>
        <?php if (in_array('chat', $s['needs'], true)): ?>
          <?php if ($chats === []): ?>
            <p class="muted"><?= te('notify.form.no_chats') ?> <a href="/bots/chats"><?= te('notify.form.chats_link') ?></a></p>
          <?php else: ?>
            <label><?= te('notify.scenarios.chat') ?>
              <select name="bot_chat_id"<?= $s['needs'] === ['chat'] ? ' required' : '' ?>>
                <option value=""><?= te('notify.form.pick') ?></option>
                <?php foreach ($chats as $v => $label): ?>
                  <option value="<?= e(ltrim($v, '#')) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
          <?php endif; ?>
        <?php endif; ?>
        <?php if (in_array('staff', $s['needs'], true)): ?>
          <details>
            <summary><?= te(in_array('chat', $s['needs'], true) ? 'notify.scenarios.or_staff' : 'notify.scenarios.staff') ?></summary>
            <div class="check-grid nf-tall" data-nf-filter="<?= te('notify.form.search') ?>">
              <?php foreach ($staff as $sid => $label): ?>
                <label class="check"><input type="checkbox" name="staff_ids[]" value="<?= e((string)$sid) ?>"> <?= e($label) ?></label>
              <?php endforeach; ?>
            </div>
          </details>
        <?php endif; ?>
        <label class="check"><input type="checkbox" name="enabled" value="1"<?= $s['for'] === 'client' ? '' : ' checked' ?>> <?= te('notify.presets.enabled') ?></label>
        <?php if ($s['for'] === 'client'): ?><p class="muted"><?= te('notify.scenarios.client_hint') ?></p><?php endif; ?>
        <button type="submit" class="btn-secondary"<?= $s['needs'] === ['chat'] && $chats === [] ? ' disabled' : '' ?>><?= te('notify.scenarios.add') ?></button>
      <?php endif; ?>
    </form>
  <?php endforeach; ?>
  </div>
</details>
<?php endif; ?>
