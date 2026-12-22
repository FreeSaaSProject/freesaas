<?php
declare(strict_types=1);
/** @var array<string,mixed> $st */
/** @var string $message */
/** @var string $error */
/** @var string $purge_extra */
$st = is_array($st ?? null) ? $st : [];
$pseudo = ($st['mode'] ?? '') === 'pseudonymized';
$plan = is_array($st['exit_plan'] ?? null) ? $st['exit_plan'] : [];
$csrf = class_exists('Csrf', false) ? Csrf::token() : '';
?>
<section class="page-head">
  <p class="lede"><?= te('import.mode.lede') ?></p>
</section>

<?php if (($message ?? '') !== ''): ?><div class="flash flash-ok"><?= e((string)$message) ?></div><?php endif; ?>
<?php if (($error ?? '') !== ''): ?><div class="flash flash-warn"><?= e((string)$error) ?></div><?php endif; ?>

<dl class="kv">
  <dt><?= te('import.mode.current') ?></dt>
  <dd><strong><?= $pseudo ? te('import.mode.pseudonymized') : te('import.mode.identified') ?></strong></dd>
  <dt><?= te('import.mode.clients_real') ?></dt><dd><?= (int)($st['real_clients'] ?? 0) ?></dd>
  <dt><?= te('import.mode.clients_pseudo') ?></dt><dd><?= (int)($st['pseudo_clients'] ?? 0) ?></dd>
  <dt><?= te('import.mode.key.title') ?></dt>
  <dd>
    <?php if (!empty($st['key']['present'])): ?>
      <?= te('import.mode.key.id') ?>: <code><?= e((string)$st['key']['id']) ?></code>
      (<?= count((array)($st['key']['ids'] ?? [])) ?>)
      — <?= !empty($st['sealed']) ? te('import.mode.key.sealed') : te('import.mode.key.not_sealed') ?>
    <?php else: ?>
      <?= te('import.mode.key.none') ?>
    <?php endif; ?>
  </dd>
  <?php if ($pseudo): ?>
  <dt><?= te('import.mode.blocked_writes') ?></dt><dd><?= (int)($st['blocked_writes_7d'] ?? 0) ?></dd>
  <?php endif; ?>
</dl>

<?php if (!$pseudo): ?>
<section>
  <h2><?= te('import.mode.enter_title') ?></h2>
  <p class="muted"><?= te('import.mode.enter_help') ?></p>
  <?php if ((int)($st['real_clients'] ?? 0) > 0): ?>
    <div class="flash flash-warn"><?= te('import.mode.enter_blocked', ['n' => (string)(int)$st['real_clients']]) ?></div>
  <?php else: ?>
  <form method="post" onsubmit="return confirm(<?= json_encode(t('import.mode.enter_confirm'), JSON_UNESCAPED_UNICODE) ?>)">
    <input type="hidden" name="action" value="enter">
    <div class="page-actions"><button type="submit" class="btn-secondary"><?= te('import.mode.enter') ?></button></div>
  </form>
  <?php endif; ?>
</section>
<?php else: ?>
<section>
  <h2><?= te('import.mode.settings_title') ?></h2>
  <form method="post" class="form-grid" style="max-width:36rem">
    <input type="hidden" name="action" value="save_settings">
    <label class="check">
      <input type="checkbox" name="keep_staff_names" value="1"<?= !empty($st['keep_staff_names']) ? ' checked' : '' ?>>
      <?= te('import.mode.keep_staff_names') ?>
    </label>
    <p class="muted form-hint"><?= te('import.mode.keep_staff_names_help') ?></p>
    <label><?= te('import.mode.purge_extra') ?>
      <input type="text" name="purge_extra_tables" value="<?= e((string)($purge_extra ?? '')) ?>" placeholder="base_crm_communications:client_id">
    </label>
    <p class="muted form-hint"><?= te('import.mode.purge_extra_help') ?></p>
    <div class="page-actions"><button type="submit" class="btn-secondary"><?= te('core.common.save') ?></button></div>
  </form>

  <form method="post" onsubmit="return confirm(<?= json_encode(t('import.mode.key.rotate_confirm'), JSON_UNESCAPED_UNICODE) ?>)">
    <input type="hidden" name="action" value="rotate_key">
    <p class="muted"><?= te('import.mode.key.rotate_note') ?></p>
    <div class="page-actions"><button type="submit" class="btn-secondary"><?= te('import.mode.key.rotate') ?></button></div>
  </form>
</section>

<section>
  <h2><?= te('import.mode.exit_title') ?></h2>
  <p class="muted"><?= te('import.mode.exit_help') ?></p>

  <h3><?= te('import.mode.plan.title') ?></h3>
  <?php if (empty($plan['tables'])): ?>
    <p class="muted">—</p>
  <?php else: ?>
  <table class="data-table">
    <thead><tr>
      <th><?= te('import.mode.plan.table') ?></th>
      <th><?= te('import.mode.plan.rows') ?></th>
      <th><?= te('import.mode.plan.method') ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ((array)$plan['tables'] as $row): ?>
      <tr>
        <td><code><?= e((string)$row['table']) ?></code></td>
        <td><?= (int)$row['rows'] ?> / <?= (int)$row['total'] ?></td>
        <td><?= ($row['method'] ?? '') === 'truncate' ? te('import.mode.plan.truncate') : te('import.mode.plan.delete') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <?php if (!empty($plan['unregistered'])): ?>
    <div class="flash flash-warn">
      <strong><?= te('import.mode.plan.blockers') ?></strong>
      <ul>
      <?php foreach ((array)$plan['unregistered'] as $u): ?>
        <li><code><?= e((string)$u['table']) ?>.<?= e((string)$u['column']) ?></code> — <?= (int)$u['rows'] ?></li>
      <?php endforeach; ?>
      </ul>
      <p><?= te('import.mode.plan.blockers_help') ?></p>
    </div>
  <?php else: ?>
  <form method="post" id="import-exit-form">
    <label class="check">
      <input type="checkbox" name="confirm" value="purge" required>
      <?= te('import.mode.exit_confirm_label') ?>
    </label>
    <div class="page-actions"><button type="submit" class="btn-danger"><?= te('import.mode.exit') ?></button></div>
  </form>
  <?= View::capture('_longjob_panel', [
    'longjobId' => 'import-exit',
    'longjobTitle' => t('import.mode.exit'),
    'longjobDualBars' => false,
    'longjobShowBytes' => false,
  ], 'core') ?>
  <script>
  (function () {
    function boot() {
      var overlay = document.getElementById('import-exit-overlay');
      if (!overlay) return;
      if (!window.LongJobPanel) { setTimeout(boot, 30); return; }
      if (overlay.getAttribute('data-bound') === '1') return;
      overlay.setAttribute('data-bound', '1');
      var panel = LongJobPanel.mount({
        root: overlay,
        startUrl: '/import/jobs/exit',
        tickUrl: '/import/jobs/exit',
        cancelUrl: '/import/jobs/exit',
        dualBars: false,
        showBytes: false,
        reloadOnOk: true,
        csrf: <?= json_encode($csrf, JSON_UNESCAPED_UNICODE) ?>,
        i18n: {
          title: <?= json_encode(t('import.mode.exit'), JSON_UNESCAPED_UNICODE) ?>,
          starting: <?= json_encode(t('core.longjob.starting'), JSON_UNESCAPED_UNICODE) ?>,
          badJson: <?= json_encode(t('core.longjob.bad_json'), JSON_UNESCAPED_UNICODE) ?>,
          doneTitle: <?= json_encode(t('core.longjob.done_title'), JSON_UNESCAPED_UNICODE) ?>,
          errorTitle: <?= json_encode(t('core.longjob.error_title'), JSON_UNESCAPED_UNICODE) ?>,
          cancelledTitle: <?= json_encode(t('core.longjob.cancelled_title'), JSON_UNESCAPED_UNICODE) ?>,
          ok: <?= json_encode(t('core.longjob.ok'), JSON_UNESCAPED_UNICODE) ?>
        }
      });
      var form = document.getElementById('import-exit-form');
      if (form) {
        form.addEventListener('submit', function (ev) {
          ev.preventDefault();
          var fd = new FormData(form);
          panel.runFormData(fd, { title: <?= json_encode(t('import.mode.exit'), JSON_UNESCAPED_UNICODE) ?> });
        });
      }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
  })();
  </script>
  <?php endif; ?>
</section>
<?php endif; ?>
