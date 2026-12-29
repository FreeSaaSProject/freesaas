<?php
declare(strict_types=1);
/** @var array<string,mixed> $rule */
/** @var array<string,mixed> $def */
/** @var array<string,mixed>|null $result */
/** @var array<string,string> $ctx values of the variables */
/** @var int $user_id */
/** @var int $client_id */
/** @var string $q */
/** @var array<string,string> $found */
$subjects = [];
foreach ((array)$rule['targets'] as $t) {
    if (($t['kind'] ?? '') === 'subject') {
        $subjects[(string)$t['subject']] = true;
    }
}
$needStaff = array_diff(array_keys($subjects), ['client']) !== [];
?>
<section class="page-head">
  <p class="lede"><?= te('notify.test.lede') ?></p>
</section>

<section class="nf-summary">
  <?php $lines = NotifyText::describe($rule); require base_path('modules/notify/views/_rule_summary.php'); ?>
</section>

<form method="post" class="form-grid nf-form">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <?php if (isset($subjects['client']) && NotifyPick::canSearchClients()): ?>
    <label><?= te('notify.test.client') ?>
      <input type="search" name="client_q" value="<?= e($q) ?>" autocomplete="off">
    </label>
    <?php if ($found !== []): ?>
      <div class="nf-checks" role="radiogroup" aria-label="<?= te('notify.test.client') ?>">
        <?php foreach ($found as $cid => $label): ?>
          <label class="check"><input type="radio" name="client_id" value="<?= (int)$cid ?>"<?= $client_id === (int)$cid ? ' checked' : '' ?>> <?= e($label) ?></label>
        <?php endforeach; ?>
      </div>
    <?php elseif ($q !== ''): ?>
      <p class="muted"><?= te('notify.send.not_found') ?></p>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($needStaff): ?>
    <label><?= te('notify.test.staff') ?>
      <select name="user_id">
        <option value="0"><?= te('notify.form.pick') ?></option>
        <?php foreach (NotifyPick::staff([$user_id]) as $sid => $label): ?>
          <option value="<?= e((string)$sid) ?>"<?= $user_id === (int)$sid ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  <?php endif; ?>
  <details class="nf-step">
    <summary><?= te('notify.test.values') ?></summary>
    <?php foreach ($ctx as $k => $v): ?>
      <label><?= e(NotifyText::variable($k)) ?>
        <input name="ctx[<?= e($k) ?>]" value="<?= e($v) ?>" autocomplete="off">
      </label>
    <?php endforeach; ?>
  </details>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('notify.rule.test_run') ?></button>
    <a class="btn-ghost" href="/notify/rules/<?= (int)$rule['id'] ?>/edit"><?= te('core.common.edit') ?></a>
  </div>
</form>

<?php if (is_array($result)): ?>
  <h3><?= te('notify.rule.test_text') ?></h3>
  <pre class="notify-pre"><?= e(NotifyTemplate::toPlain((string)($result['text'] ?? ''))) ?></pre>
  <h3><?= te('notify.rule.test_recipients') ?></h3>
  <?php if (($result['results'] ?? []) === []): ?>
    <p class="muted"><?= te('notify.test.nobody') ?></p>
  <?php else: $results = $result['results']; $dry = true; require base_path('modules/notify/views/_results.php'); endif; ?>
<?php endif; ?>
