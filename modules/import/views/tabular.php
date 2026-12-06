<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var string $schema */
/** @var list<string> $schemas */
/** @var list<string> $fields */
/** @var list<string> $headers */
/** @var array<string,string> $mapping */
/** @var int $row_count */
/** @var list<list<string>> $row_sample */
/** @var array<string,mixed>|null $report */
?>
<p class="lede"><?= te('import.tabular.lede') ?></p>
<?php if ($message !== ''): ?><p class="flash ok"><?= e($message) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="flash err"><?= e($error) ?></p><?php endif; ?>

<form method="post" enctype="multipart/form-data" class="form-grid">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <input type="hidden" name="action" value="upload">
  <label><?= te('import.tabular.schema') ?>
    <select name="schema">
      <?php foreach ($schemas as $s): ?>
        <option value="<?= e($s) ?>"<?= $schema === $s ? ' selected' : '' ?>><?= e($s) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('import.tabular.file') ?>
    <input type="file" name="file" accept=".csv,.tsv,.xlsx,text/csv" required>
  </label>
  <button type="submit" class="btn"><?= te('import.tabular.upload') ?></button>
</form>

<?php if ($headers !== []): ?>
<section style="margin-top:1.5rem">
  <h2><?= te('import.tabular.mapping') ?></h2>
  <p class="muted"><?= e((string)$row_count) ?> rows</p>
  <form method="post" class="form-grid" data-import-tabular-apply="1">
    <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
    <input type="hidden" name="schema" value="<?= e($schema) ?>">
    <?php foreach ($fields as $field): ?>
      <label><?= te('import.tabular.field') ?>: <?= e($field) ?>
        <select name="map_<?= e($field) ?>">
          <option value="">—</option>
          <?php foreach ($headers as $h): ?>
            <option value="<?= e($h) ?>"<?= (($mapping[$field] ?? '') === $h) ? ' selected' : '' ?>><?= e($h) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    <?php endforeach; ?>
    <div class="page-actions">
      <button type="submit" name="action" value="dry_run" class="btn-secondary"><?= te('import.tabular.dry_run') ?></button>
      <button type="submit" name="action" value="apply" class="btn" data-import-apply="1"><?= te('import.tabular.apply') ?></button>
    </div>
  </form>

  <?= View::capture('_longjob_panel', [
    'longjobId' => 'import-tabular',
    'longjobTitle' => t('import.tabular.title'),
    'longjobDualBars' => false,
    'longjobShowBytes' => false,
  ], 'core') ?>
  <script>
  (function () {
    function boot() {
      var overlay = document.getElementById('import-tabular-overlay');
      if (!overlay) return;
      if (!window.LongJobPanel) { setTimeout(boot, 30); return; }
      if (overlay.getAttribute('data-bound') === '1') return;
      overlay.setAttribute('data-bound', '1');
      var panel = LongJobPanel.mount({
        root: overlay,
        startUrl: '/import/jobs/tabular',
        tickUrl: '/import/jobs/tabular',
        cancelUrl: '/import/jobs/tabular',
        dualBars: false,
        showBytes: false,
        reloadOnOk: true,
        csrf: <?= json_encode(class_exists('Csrf', false) ? Csrf::token() : '', JSON_UNESCAPED_UNICODE) ?>,
        i18n: {
          title: <?= json_encode(t('import.tabular.title'), JSON_UNESCAPED_UNICODE) ?>,
          starting: <?= json_encode(t('core.longjob.starting'), JSON_UNESCAPED_UNICODE) ?>,
          badJson: <?= json_encode(t('core.longjob.bad_json'), JSON_UNESCAPED_UNICODE) ?>,
          doneTitle: <?= json_encode(t('core.longjob.done_title'), JSON_UNESCAPED_UNICODE) ?>,
          errorTitle: <?= json_encode(t('core.longjob.error_title'), JSON_UNESCAPED_UNICODE) ?>,
          cancelledTitle: <?= json_encode(t('core.longjob.cancelled_title'), JSON_UNESCAPED_UNICODE) ?>,
          ok: <?= json_encode(t('core.longjob.ok'), JSON_UNESCAPED_UNICODE) ?>
        }
      });
      var form = document.querySelector('[data-import-tabular-apply]');
      if (!form) return;
      form.addEventListener('submit', function (ev) {
        var submitter = ev.submitter || document.activeElement;
        var act = submitter && submitter.getAttribute ? submitter.getAttribute('value') : '';
        if (act !== 'apply') return;
        ev.preventDefault();
        var fd = new FormData(form);
        panel.runFormData(fd, { title: <?= json_encode(t('import.tabular.apply'), JSON_UNESCAPED_UNICODE) ?> });
      });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
  })();
  </script>

  <?php if ($row_sample !== []): ?>
  <h3>Sample</h3>
  <pre class="code-block"><?= e(json_encode($row_sample, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '') ?></pre>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if (is_array($report)): ?>
<section>
  <h2>Report</h2>
  <pre class="code-block"><?= e(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '') ?></pre>
</section>
<?php endif; ?>
