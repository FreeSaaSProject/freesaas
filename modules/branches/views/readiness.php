<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $report */
/** @var list<array<string,mixed>> $branches */
/** @var int $target */
/** @var list<string> $selected */
/** @var bool $byStaff */
/** @var bool $autostart */
/** @var list<array{id:int,name:string}> $operators */
$path = '/branches/readiness';
$requiredLeft = 0;
foreach ($report as $r) {
    if (!empty($r['required'])) {
        $requiredLeft += (int)$r['unassigned'];
    }
}
?>
<section class="page-head">
  <h1><?= te('branches.ready.title') ?></h1>
  <p class="muted"><?= te('branches.ready.hint') ?></p>
</section>

<?php if ($requiredLeft > 0): ?>
  <div class="flash flash-warn"><?= e(t('branches.ready.pending', ['n' => $requiredLeft])) ?></div>
<?php else: ?>
  <div class="flash flash-ok"><?= te('branches.ready.all_ok') ?></div>
<?php endif; ?>

<form method="post" action="<?= e($path) ?>" data-branches-readiness<?= $autostart ? ' data-autostart="1"' : '' ?>
      data-confirm="<?= e(t('branches.ready.confirm')) ?>">
  <div class="table-wrap">
    <table class="data">
      <thead>
        <tr>
          <th></th>
          <th><?= te('branches.ready.col.scope') ?></th>
          <th><?= te('branches.ready.col.kind') ?></th>
          <th><?= te('branches.ready.col.total') ?></th>
          <th><?= te('branches.ready.col.unassigned') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($report as $r):
        $key = (string)$r['key'];
        $left = (int)$r['unassigned'];
      ?>
        <tr>
          <td>
            <?php if ($left > 0): ?>
              <input type="checkbox" name="scopes[]" value="<?= e($key) ?>"<?= in_array($key, $selected, true) ? ' checked' : '' ?>>
            <?php endif; ?>
          </td>
          <td><?= te((string)$r['label']) ?></td>
          <td class="muted"><?= !empty($r['required']) ? te('branches.ready.kind.required') : te('branches.ready.kind.shared') ?></td>
          <td><?= (int)$r['total'] ?></td>
          <td>
            <?php if ($left > 0): ?>
              <span class="branch-badge branch-badge-warn"><?= $left ?></span>
            <?php else: ?>
              <span class="muted">0</span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$report): ?>
        <tr><td colspan="5" class="muted"><?= te('core.common.empty') ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>

  <fieldset>
    <legend><?= te('branches.ready.attach') ?></legend>
    <label><?= te('branches.ready.target') ?>
      <select name="target_branch_id" required>
        <?php foreach ($branches as $b): ?>
          <option value="<?= (int)$b['id'] ?>"<?= (int)$b['id'] === (int)$target ? ' selected' : '' ?>><?= e((string)$b['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="check"><input type="checkbox" name="by_staff" value="1"<?= $byStaff ? ' checked' : '' ?>> <?= te('branches.ready.by_staff') ?></label>
    <p class="muted"><?= te('branches.ready.order_hint') ?></p>
    <p class="muted"><?= te('branches.ready.shared_hint') ?></p>
  </fieldset>

  <div class="page-actions">
    <button class="btn-secondary" type="submit" data-dry-run="1"><?= te('branches.ready.preview') ?></button>
    <button class="btn-primary" type="submit" data-dry-run="0"><?= te('branches.ready.apply') ?></button>
  </div>
</form>

<?= View::capture('_longjob_panel', [
  'longjobId' => 'branches-readiness',
  'longjobTitle' => t('branches.ready.attach'),
  'longjobDualBars' => false,
  'longjobShowBytes' => false,
], 'core') ?>
<div id="branches-readiness-boot" hidden
     data-csrf="<?= e(class_exists('Csrf', false) ? Csrf::token() : '') ?>"
     data-i18n="<?= e(json_encode([
         'title' => t('branches.ready.attach'),
         'titlePreview' => t('branches.ready.preview_title'),
         'starting' => t('core.longjob.starting'),
         'badJson' => t('core.longjob.bad_json'),
         'doneTitle' => t('branches.ready.result_title'),
         'errorTitle' => t('core.longjob.error_title'),
         'cancelledTitle' => t('core.longjob.cancelled_title'),
         'empty' => t('branches.ready.nothing'),
     ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}') ?>"></div>

<?php if ($operators): ?>
  <h2><?= te('branches.ready.operators_title') ?></h2>
  <p class="muted"><?= te('branches.ready.operators_hint') ?></p>
  <ul>
    <?php foreach ($operators as $o): ?>
      <li><a href="/users/<?= (int)$o['id'] ?>/edit"><?= e($o['name']) ?></a></li>
    <?php endforeach; ?>
  </ul>
<?php endif; ?>
