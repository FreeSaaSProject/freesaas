<?php
declare(strict_types=1);
/** @var array<string,mixed> $payload */
/** @var bool $canManage */
/** @var bool $canSync */
/** @var string $csrf */
$connections = $payload['connections'];
$configs = $payload['configurations'];
?>
<p class="muted"><?= te('onec.lede') ?></p>
<?php if ($payload['data_mode'] === 'pseudonymized'): ?>
  <div class="flash flash-warn"><?= te('onec.mode.pseudo') ?></div>
<?php endif; ?>

<p class="page-actions">
  <?php if ($canManage): ?><a class="btn-primary" href="/onec/connection"><?= te('onec.connection.new') ?></a><?php endif; ?>
  <a class="btn-secondary" href="/onec/runs"><?= te('onec.runs.title') ?></a>
</p>

<?php if ($configs === []): ?>
  <div class="flash flash-warn"><?= te('onec.no_plugins') ?></div>
<?php endif; ?>

<?php if ($connections === []): ?>
  <p class="muted"><?= te('onec.empty') ?></p>
<?php else: ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('onec.col.connection') ?></th>
        <th><?= te('onec.col.config') ?></th>
        <th><?= te('onec.col.entities') ?></th>
        <th><?= te('onec.col.last_run') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($connections as $c): ?>
      <?php $lr = $c['last_run']; ?>
      <tr>
        <td>
          <?php if ($canManage): ?><a href="/onec/connection?id=<?= (int)$c['id'] ?>"><?= e((string)$c['name']) ?></a><?php else: ?><?= e((string)$c['name']) ?><?php endif; ?>
          <br><code class="muted"><?= e((string)$c['code']) ?></code>
          <?php if (empty($c['enabled'])): ?><span class="muted">· <?= te('onec.off') ?></span><?php endif; ?>
          <?php if ((string)$c['transport'] === 'mock'): ?><span class="muted">· <?= te('onec.f.transport_mock') ?></span><?php endif; ?>
          <?php if (!empty($c['push_enabled'])): ?><span class="muted">· <?= te('onec.f.push_on') ?></span><?php endif; ?>
        </td>
        <td><?= $c['config_label'] !== '' ? e((string)$c['config_label']) : '—' ?><?= $c['draft'] ? ' <span class="muted">· ' . te('onec.draft') . '</span>' : '' ?></td>
        <td><?= e(implode(', ', (array)$c['entities_enabled'])) ?: '—' ?></td>
        <td>
          <?php if ($lr === null): ?>
            <span class="muted">—</span>
          <?php else: ?>
            <?= e(date('Y-m-d H:i', (int)$lr['started_at'])) ?>
            · <?= te('onec.status.' . $lr['status']) ?>
            <span class="muted">(<?= (int)$lr['fetched'] ?>/<?= (int)$lr['created'] + (int)$lr['updated'] ?>/<?= (int)$lr['errors'] ?>)</span>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($canSync && (string)$c['config_id'] !== '' && !empty($c['enabled'])): ?>
          <form method="post" class="inline-form" data-onec-run>
            <input type="hidden" name="connection_id" value="<?= (int)$c['id'] ?>">
            <label class="check"><input type="checkbox" name="dry_run" value="1" checked> <?= te('onec.dry_run') ?></label>
            <input type="date" name="since" title="<?= e(t('onec.since_help')) ?>">
            <button type="submit" class="btn-secondary"><?= te('onec.sync_now') ?></button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<h2><?= te('onec.plugins') ?></h2>
<?php foreach ($configs as $cfg): ?>
  <p><code><?= e((string)$cfg['id']) ?></code> — <?= e((string)$cfg['label']) ?><?= $cfg['draft'] ? ' <span class="muted">· ' . te('onec.draft') . '</span>' : '' ?><?= $cfg['valid'] ? '' : ' <span class="muted">· ' . te('onec.invalid') . '</span>' ?></p>
<?php endforeach; ?>

<?php if ($canSync): ?>
<?= View::capture('_longjob_panel', [
  'longjobId' => 'onec-sync',
  'longjobTitle' => t('onec.sync_now'),
  'longjobDualBars' => false,
  'longjobShowBytes' => false,
], 'core') ?>
<script>
(function () {
  function boot() {
    var overlay = document.getElementById('onec-sync-overlay');
    if (!overlay) return;
    if (!window.LongJobPanel) { setTimeout(boot, 30); return; }
    if (overlay.getAttribute('data-bound') === '1') return;
    overlay.setAttribute('data-bound', '1');
    var panel = LongJobPanel.mount({
      root: overlay,
      startUrl: '/onec/longjob',
      tickUrl: '/onec/longjob',
      cancelUrl: '/onec/longjob',
      dualBars: false,
      showBytes: false,
      reloadOnOk: true,
      csrf: <?= json_encode($csrf, JSON_UNESCAPED_UNICODE) ?>,
      i18n: {
        title: <?= json_encode(t('onec.sync_now'), JSON_UNESCAPED_UNICODE) ?>,
        starting: <?= json_encode(t('core.longjob.starting'), JSON_UNESCAPED_UNICODE) ?>,
        badJson: <?= json_encode(t('core.longjob.bad_json'), JSON_UNESCAPED_UNICODE) ?>,
        doneTitle: <?= json_encode(t('core.longjob.done_title'), JSON_UNESCAPED_UNICODE) ?>,
        errorTitle: <?= json_encode(t('core.longjob.error_title'), JSON_UNESCAPED_UNICODE) ?>,
        cancelledTitle: <?= json_encode(t('core.longjob.cancelled_title'), JSON_UNESCAPED_UNICODE) ?>,
        ok: <?= json_encode(t('core.longjob.ok'), JSON_UNESCAPED_UNICODE) ?>
      }
    });
    document.querySelectorAll('[data-onec-run]').forEach(function (form) {
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var fd = new FormData(form);
        panel.runFormData(fd, { title: <?= json_encode(t('onec.sync_now'), JSON_UNESCAPED_UNICODE) ?> });
      });
    });
  }
  boot();
})();
</script>
<?php endif; ?>
