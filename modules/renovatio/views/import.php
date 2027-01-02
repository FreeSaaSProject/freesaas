<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var array<string,mixed>|null $report */
/** @var bool $api_ready */
/** @var bool $pull_enabled */
/** @var bool $push_enabled */
/** @var string $appointment_sot */
/** @var string $data_scope */
/** @var string $effective_scope */
/** @var array<string,mixed>|null $last_refs */
/** @var array<string,mixed>|null $last_clients */
/** @var array<string,mixed>|null $last_schedule */
$pullDisabled = (!$pull_enabled || !$api_ready) ? ' disabled' : '';
$kinds = [
    'refs' => 'renovatio.import.refs',
    'clients' => 'renovatio.import.clients',
    'schedule' => 'renovatio.import.schedule',
    'workweeks' => 'renovatio.import.workweeks',
    'payments' => 'renovatio.import.payments',
];
?>
<section class="page-head">
  <h1><?= te('renovatio.import.title') ?></h1>
  <p class="muted"><?= te('renovatio.import.lede') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<?php if (!$api_ready): ?>
  <div class="flash flash-warn">
    <?= te('renovatio.status.missing') ?>
    — <a href="/renovatio/settings"><?= te('renovatio.menu.settings') ?></a>
  </div>
<?php elseif (!$pull_enabled): ?>
  <div class="flash flash-warn">
    <?= te('renovatio.status.off') ?>
    — <a href="/renovatio/settings"><?= te('renovatio.menu.settings') ?></a>
  </div>
<?php endif; ?>

<section>
  <h2><?= te('renovatio.import.section_pull') ?></h2>
  <?php foreach ($kinds as $kind => $labelKey): ?>
  <form method="post" class="form-grid" style="margin-top:1rem" data-renovatio-import="<?= e($kind) ?>">
    <input type="hidden" name="action" value="<?= e($kind) ?>">
    <label class="check"><input type="checkbox" name="dry_run" value="1" checked> <?= te('renovatio.import.dry_run') ?></label>
    <div class="page-actions">
      <button class="<?= $kind === 'refs' ? 'btn-primary' : 'btn-secondary' ?>" type="submit"<?= $pullDisabled ?>><?= te($labelKey) ?></button>
    </div>
  </form>
  <?php endforeach; ?>
  <?php if (!empty($push_enabled)): ?>
  <form method="post" class="form-grid" style="margin-top:1rem" data-renovatio-import="outbox">
    <input type="hidden" name="action" value="outbox">
    <div class="page-actions">
      <button class="btn-secondary" type="submit"<?= !$api_ready ? ' disabled' : '' ?>><?= te('renovatio.import.outbox') ?></button>
    </div>
  </form>
  <?php endif; ?>
</section>

<?= View::capture('_longjob_panel', [
  'longjobId' => 'renovatio-import',
  'longjobTitle' => t('renovatio.import.title'),
  'longjobDualBars' => false,
  'longjobShowBytes' => false,
], 'core') ?>
<script>
(function () {
  var kindTitles = {
    refs: <?= json_encode(t('renovatio.import.refs'), JSON_UNESCAPED_UNICODE) ?>,
    clients: <?= json_encode(t('renovatio.import.clients'), JSON_UNESCAPED_UNICODE) ?>,
    schedule: <?= json_encode(t('renovatio.import.schedule'), JSON_UNESCAPED_UNICODE) ?>,
    workweeks: <?= json_encode(t('renovatio.import.workweeks'), JSON_UNESCAPED_UNICODE) ?>,
    payments: <?= json_encode(t('renovatio.import.payments'), JSON_UNESCAPED_UNICODE) ?>,
    outbox: <?= json_encode(t('renovatio.import.outbox'), JSON_UNESCAPED_UNICODE) ?>
  };
  function boot() {
    var overlay = document.getElementById('renovatio-import-overlay');
    if (!overlay) return;
    if (!window.LongJobPanel) { setTimeout(boot, 30); return; }
    if (overlay.getAttribute('data-bound') === '1') return;
    overlay.setAttribute('data-bound', '1');
    var panel = LongJobPanel.mount({
      root: overlay,
      startUrl: '/renovatio/import/longjob',
      tickUrl: '/renovatio/import/longjob',
      cancelUrl: '/renovatio/import/longjob',
      dualBars: false,
      showBytes: false,
      reloadOnOk: true,
      csrf: <?= json_encode(class_exists('Csrf', false) ? Csrf::token() : '', JSON_UNESCAPED_UNICODE) ?>,
      i18n: {
        title: <?= json_encode(t('renovatio.import.title'), JSON_UNESCAPED_UNICODE) ?>,
        starting: <?= json_encode(t('core.longjob.starting'), JSON_UNESCAPED_UNICODE) ?>,
        badJson: <?= json_encode(t('core.longjob.bad_json'), JSON_UNESCAPED_UNICODE) ?>,
        doneTitle: <?= json_encode(t('core.longjob.done_title'), JSON_UNESCAPED_UNICODE) ?>,
        errorTitle: <?= json_encode(t('core.longjob.error_title'), JSON_UNESCAPED_UNICODE) ?>,
        cancelledTitle: <?= json_encode(t('core.longjob.cancelled_title'), JSON_UNESCAPED_UNICODE) ?>,
        ok: <?= json_encode(t('core.longjob.ok'), JSON_UNESCAPED_UNICODE) ?>
      }
    });
    document.querySelectorAll('[data-renovatio-import]').forEach(function (form) {
      form.addEventListener('submit', function (ev) {
        var btn = form.querySelector('button[type="submit"]');
        if (btn && btn.disabled) return;
        ev.preventDefault();
        var kind = form.getAttribute('data-renovatio-import') || 'refs';
        var fd = new FormData(form);
        fd.set('kind', kind);
        panel.runFormData(fd, { title: kindTitles[kind] || kind });
      });
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
</script>

<?php if (is_array($report)): ?>
<section>
  <h2><?= te('renovatio.import.report') ?></h2>
  <pre class="code-block"><?= e(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '') ?></pre>
</section>
<?php endif; ?>

<section>
  <h2><?= te('renovatio.import.last_refs') ?></h2>
  <?php if (!is_array($last_refs)): ?>
    <p class="muted"><?= te('renovatio.status.none') ?></p>
  <?php else: ?>
    <pre class="code-block"><?= e(json_encode($last_refs, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '') ?></pre>
  <?php endif; ?>
</section>
<section>
  <h2><?= te('renovatio.import.last_clients') ?></h2>
  <?php if (!is_array($last_clients)): ?>
    <p class="muted"><?= te('renovatio.status.none') ?></p>
  <?php else: ?>
    <pre class="code-block"><?= e(json_encode($last_clients, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '') ?></pre>
  <?php endif; ?>
</section>
<section>
  <h2><?= te('renovatio.import.last_schedule') ?></h2>
  <?php if (!is_array($last_schedule)): ?>
    <p class="muted"><?= te('renovatio.status.none') ?></p>
  <?php else: ?>
    <pre class="code-block"><?= e(json_encode($last_schedule, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '') ?></pre>
  <?php endif; ?>
</section>
<p class="muted"><?= te('renovatio.import.sot_note', ['sot' => $appointment_sot]) ?></p>
<p class="muted"><?= te('renovatio.import.scope_note', ['scope' => $effective_scope]) ?></p>
