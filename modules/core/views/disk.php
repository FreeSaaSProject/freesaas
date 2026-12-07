<?php
declare(strict_types=1);
/** @var array<string,mixed> $report */
/** @var list<string> $deep_roots */
$vol = is_array($report['volume'] ?? null) ? $report['volume'] : [];
$free = isset($vol['free_bytes']) ? (int)$vol['free_bytes'] : null;
$total = isset($vol['total_bytes']) ? (int)$vol['total_bytes'] : null;
$dbBytes = (int)($report['db_bytes'] ?? 0);
$truncated = !empty($report['truncated']);
$entries = is_array($report['entries'] ?? null) ? $report['entries'] : [];
$deepRoots = is_array($deep_roots ?? null) ? $deep_roots : ['var'];
?>
<section class="page-head">
  <p class="lede"><?= te('core.disk.lede') ?></p>
</section>

<div class="flash <?= $truncated ? 'flash-warn' : 'flash-ok' ?>">
  <?php if ($free !== null && $total !== null): ?>
    <?= te('core.disk.volume_summary', [
        'free' => DiskUsage::formatBytes($free),
        'total' => DiskUsage::formatBytes($total),
        'pct' => (string)(int)($vol['free_pct'] ?? 0),
        'db' => DiskUsage::formatBytes($dbBytes),
    ]) ?>
  <?php else: ?>
    <?= te('core.disk.volume_unknown', ['db' => DiskUsage::formatBytes($dbBytes)]) ?>
  <?php endif; ?>
  <?php if ($truncated): ?>
    <div class="muted"><?= te('core.disk.snapshot_truncated') ?></div>
  <?php endif; ?>
  <span class="muted"> · <?= e(date('Y-m-d H:i:s', (int)($report['checked_at'] ?? time()))) ?>
    · <?= te('core.disk.elapsed', ['ms' => (string)(int)($report['elapsed_ms'] ?? 0)]) ?></span>
</div>

<div class="page-actions" style="margin-bottom:1rem">
  <a class="btn" href="/disk"><?= te('core.disk.refresh') ?></a>
</div>

<table class="data-table">
  <thead>
    <tr>
      <th><?= te('core.disk.col.path') ?></th>
      <th><?= te('core.disk.col.size') ?></th>
      <th><?= te('core.disk.col.files') ?></th>
      <th><?= te('core.disk.col.status') ?></th>
      <th><?= te('core.disk.col.hint') ?></th>
    </tr>
  </thead>
  <tbody>
    <?php if ($entries === []): ?>
      <tr><td colspan="5" class="muted"><?= te('core.disk.empty') ?></td></tr>
    <?php endif; ?>
    <?php foreach ($entries as $row): ?>
      <?php
        if (!is_array($row)) {
            continue;
        }
        $path = (string)($row['path'] ?? '');
        $labelKey = (string)($row['label_key'] ?? '');
        $label = $labelKey !== '' ? t($labelKey) : '';
        if ($label === $labelKey) {
            $label = '';
        }
        $st = !empty($row['error']) ? 'error' : (!empty($row['truncated']) ? 'trunc' : 'ok');
        $hintKey = (string)($row['hint_key'] ?? '');
        $hint = $hintKey !== '' ? t($hintKey) : '';
        if ($hint === $hintKey) {
            $hint = '';
        }
        $href = (string)($row['hint_href'] ?? '');
      ?>
      <tr>
        <td>
          <code><?= e($path) ?></code>
          <?php if ($label !== ''): ?>
            <div class="muted"><?= e($label) ?></div>
          <?php endif; ?>
        </td>
        <td><?= e((string)($row['bytes_label'] ?? DiskUsage::formatBytes((int)($row['bytes'] ?? 0)))) ?></td>
        <td><?= e((string)(int)($row['files'] ?? 0)) ?></td>
        <td><span class="pill<?= $st === 'ok' ? ' ok' : ($st === 'error' ? ' warn' : '') ?>"><?= te('core.disk.status.' . $st) ?></span></td>
        <td class="muted">
          <?php if ($href !== '' && $hint !== ''): ?>
            <a href="<?= e($href) ?>"><?= e($hint) ?></a>
          <?php else: ?>
            <?= e($hint) ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>

<section class="calendar-section" style="margin-top:1.5rem">
  <h2 class="subhead"><?= te('core.disk.deep_heading') ?></h2>
  <p class="muted"><?= te('core.disk.deep_lede') ?></p>
  <form method="post" id="disk-deep-form" class="page-actions" style="gap:0.5rem;align-items:center;flex-wrap:wrap">
    <label>
      <span class="muted"><?= te('core.disk.deep_root') ?></span>
      <select name="root" id="disk-deep-root">
        <?php foreach ($deepRoots as $r): ?>
          <option value="<?= e($r) ?>"<?= $r === 'var' ? ' selected' : '' ?>><?= e($r) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="btn-primary" type="submit"><?= te('core.disk.deep_run') ?></button>
  </form>
  <?= View::capture('_longjob_panel', [
      'longjobId' => 'core-disk-scan',
      'longjobTitle' => t('core.disk.deep_run'),
      'longjobDualBars' => false,
      'longjobShowBytes' => true,
  ], 'core') ?>
  <div id="disk-deep-result" class="calendar-section" style="display:none;margin-top:1rem"></div>
</section>

<script>
(function () {
  function boot() {
    var form = document.getElementById('disk-deep-form');
    var overlay = document.getElementById('core-disk-scan-overlay');
    var resultBox = document.getElementById('disk-deep-result');
    if (!form || !overlay) return;
    if (!window.LongJobPanel) { setTimeout(boot, 30); return; }
    if (form.getAttribute('data-bound') === '1') return;
    form.setAttribute('data-bound', '1');
    var panel = LongJobPanel.mount({
      root: overlay,
      startUrl: '/disk/longjob',
      tickUrl: '/disk/longjob',
      cancelUrl: '/disk/longjob',
      dualBars: false,
      showBytes: true,
      reloadOnOk: false,
      csrf: <?= json_encode(class_exists('Csrf', false) ? Csrf::token() : '', JSON_UNESCAPED_UNICODE) ?>,
      i18n: {
        title: <?= json_encode(t('core.disk.deep_run'), JSON_UNESCAPED_UNICODE) ?>,
        starting: <?= json_encode(t('core.longjob.starting'), JSON_UNESCAPED_UNICODE) ?>,
        badJson: <?= json_encode(t('core.longjob.bad_json'), JSON_UNESCAPED_UNICODE) ?>,
        doneTitle: <?= json_encode(t('core.longjob.done_title'), JSON_UNESCAPED_UNICODE) ?>,
        errorTitle: <?= json_encode(t('core.longjob.error_title'), JSON_UNESCAPED_UNICODE) ?>,
        cancelledTitle: <?= json_encode(t('core.longjob.cancelled_title'), JSON_UNESCAPED_UNICODE) ?>,
        ok: <?= json_encode(t('core.longjob.ok'), JSON_UNESCAPED_UNICODE) ?>
      },
      onDone: function (job) {
        if (!resultBox || !job || !job.result) return;
        function esc(s) {
          return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }
        var entries = job.result.entries || [];
        var top = job.result.top_files || [];
        var html = '<h3 class="subhead"><?= te('core.disk.deep_result') ?></h3>';
        html += '<p class="muted">' + esc(job.result.root || '') + ' · ' + esc(job.result.bytes_label || '') +
          ' · ' + esc(job.result.files || 0) + ' ' + <?= json_encode(t('core.disk.files_unit'), JSON_UNESCAPED_UNICODE) ?> + '</p>';
        html += '<table class="data-table"><thead><tr><th><?= te('core.disk.col.path') ?></th>' +
          '<th><?= te('core.disk.col.size') ?></th><th><?= te('core.disk.col.files') ?></th></tr></thead><tbody>';
        entries.forEach(function (e) {
          html += '<tr><td><code>' + esc(e.path || '') + '</code></td><td>' + esc(e.bytes_label || '') +
            '</td><td>' + esc(e.files || 0) + '</td></tr>';
        });
        html += '</tbody></table>';
        if (top.length) {
          html += '<h3 class="subhead" style="margin-top:1rem"><?= te('core.disk.top_files') ?></h3>';
          html += '<table class="data-table"><thead><tr><th><?= te('core.disk.col.path') ?></th>' +
            '<th><?= te('core.disk.col.size') ?></th></tr></thead><tbody>';
          top.forEach(function (e) {
            html += '<tr><td><code>' + esc(e.path || '') + '</code></td><td>' + esc(e.bytes_label || '') + '</td></tr>';
          });
          html += '</tbody></table>';
        }
        resultBox.innerHTML = html;
        resultBox.style.display = '';
      }
    });
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var fd = new FormData();
      var sel = document.getElementById('disk-deep-root');
      if (sel) fd.set('root', sel.value);
      if (resultBox) { resultBox.style.display = 'none'; resultBox.innerHTML = ''; }
      panel.runFormData(fd, {});
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
</script>
