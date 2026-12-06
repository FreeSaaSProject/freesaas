<?php
declare(strict_types=1);
/** @var array<string,mixed> $row */
/** @var list<array<string,mixed>> $items */
/** @var bool $rolled_back */
$id = (int)$row['ID'];
$stKey = 'import.status.' . (string)$row['STATUS'];
$stLabel = t($stKey);
if ($stLabel === $stKey) {
    $stLabel = (string)$row['STATUS'];
}
?>
<?php if (!empty($rolled_back)): ?>
  <p class="flash ok"><?= te('import.longjob.rollback_done', ['n' => '…']) ?></p>
<?php endif; ?>

<dl class="kv">
  <dt><?= te('import.list.col.source') ?></dt><dd><?= e((string)$row['SOURCE']) ?></dd>
  <dt><?= te('import.list.col.external') ?></dt><dd><?= e((string)$row['EXTERNAL_BATCH_ID']) ?></dd>
  <dt><?= te('import.list.col.status') ?></dt><dd><?= e($stLabel) ?></dd>
  <dt><?= te('import.list.col.counts') ?></dt>
  <dd><?= (int)$row['CREATED'] ?> / <?= (int)$row['UPDATED'] ?> / <?= (int)$row['ERRORS'] ?> (skip <?= (int)$row['SKIPPED'] ?>)</dd>
</dl>

<?php if (Auth::can('import.manage') && (string)$row['STATUS'] === 'applied'): ?>
<div class="page-actions">
  <form method="post" data-import-rollback="1" onsubmit="return confirm(<?= json_encode(t('import.batch.rollback_confirm'), JSON_UNESCAPED_UNICODE) ?>)">
    <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
    <input type="hidden" name="action" value="rollback">
    <input type="hidden" name="batch_id" value="<?= $id ?>">
    <button type="submit" class="btn-secondary"><?= te('import.batch.rollback') ?></button>
  </form>
</div>
<?= View::capture('_longjob_panel', [
  'longjobId' => 'import-rollback',
  'longjobTitle' => t('import.batch.rollback'),
  'longjobDualBars' => false,
  'longjobShowBytes' => false,
], 'core') ?>
<script>
(function () {
  function boot() {
    var overlay = document.getElementById('import-rollback-overlay');
    if (!overlay) return;
    if (!window.LongJobPanel) { setTimeout(boot, 30); return; }
    if (overlay.getAttribute('data-bound') === '1') return;
    overlay.setAttribute('data-bound', '1');
    var panel = LongJobPanel.mount({
      root: overlay,
      startUrl: '/import/jobs/rollback',
      tickUrl: '/import/jobs/rollback',
      cancelUrl: '/import/jobs/rollback',
      dualBars: false,
      showBytes: false,
      reloadOnOk: true,
      csrf: <?= json_encode(class_exists('Csrf', false) ? Csrf::token() : '', JSON_UNESCAPED_UNICODE) ?>,
      i18n: {
        title: <?= json_encode(t('import.batch.rollback'), JSON_UNESCAPED_UNICODE) ?>,
        starting: <?= json_encode(t('core.longjob.starting'), JSON_UNESCAPED_UNICODE) ?>,
        badJson: <?= json_encode(t('core.longjob.bad_json'), JSON_UNESCAPED_UNICODE) ?>,
        doneTitle: <?= json_encode(t('core.longjob.done_title'), JSON_UNESCAPED_UNICODE) ?>,
        errorTitle: <?= json_encode(t('core.longjob.error_title'), JSON_UNESCAPED_UNICODE) ?>,
        cancelledTitle: <?= json_encode(t('core.longjob.cancelled_title'), JSON_UNESCAPED_UNICODE) ?>,
        ok: <?= json_encode(t('core.longjob.ok'), JSON_UNESCAPED_UNICODE) ?>
      }
    });
    var form = document.querySelector('[data-import-rollback]');
    if (form) {
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var fd = new FormData(form);
        fd.delete('action');
        panel.runFormData(fd, { title: <?= json_encode(t('import.batch.rollback'), JSON_UNESCAPED_UNICODE) ?> });
      });
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
</script>
<?php endif; ?>

<h2><?= te('import.batch.items') ?></h2>
<?php if ($items === []): ?>
  <p class="muted">—</p>
<?php else: ?>
<table class="data-table">
  <thead>
    <tr>
      <th>entity</th>
      <th>external_id</th>
      <th>local_id</th>
      <th>action</th>
      <th>error</th>
    </tr>
  </thead>
  <tbody>
    <?php foreach ($items as $it): ?>
      <tr>
        <td><?= e((string)$it['ENTITY']) ?></td>
        <td><?= e((string)$it['EXTERNAL_ID']) ?></td>
        <td><?= (int)$it['LOCAL_ID'] ?></td>
        <td><?= e((string)$it['ACTION']) ?></td>
        <td><?= e((string)$it['ERROR']) ?></td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
