<?php
declare(strict_types=1);
/** @var array<string,mixed> $adv */
/** @var string $message */
/** @var string $error */
/** @var bool $canManage */
$message = (string)($message ?? '');
$error = (string)($error ?? '');
$canManage = !empty($canManage);
$counts = is_array($adv['counts'] ?? null) ? $adv['counts'] : [];
$status = (string)($adv['status'] ?? 'ok');
$recalcTs = isset($adv['recalc_ts']) ? (int)$adv['recalc_ts'] : 0;

$attention = [];
$okItems = [];
foreach ($adv['items'] as $it) {
    if ($it['severity'] === 'ok') {
        $okItems[] = $it;
    } else {
        $attention[(string)$it['owner']][] = $it;
    }
}
$hidden = $adv['hidden'];
$snoozed = $adv['snoozed'];
?>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<div class="advisor-summary advisor-sev-<?= e($status) ?>">
  <div class="advisor-summary-main">
    <strong><?= te('advisor.status.' . $status) ?></strong>
    <span class="muted">
      <?= te('advisor.counts', [
          'danger' => (string)(int)($counts['danger'] ?? 0),
          'warn' => (string)(int)($counts['warn'] ?? 0),
          'info' => (string)(int)($counts['info'] ?? 0),
      ]) ?>
    </span>
    <span class="muted advisor-recalc-when">
      <?= $recalcTs > 0
          ? te('advisor.last_recalc', ['when' => I18n::formatDate($recalcTs, 'datetime')])
          : te('advisor.never_recalc') ?>
    </span>
  </div>
  <div class="page-actions">
    <button type="button" class="btn-primary" data-advisor-recalc><?= te('advisor.btn.recalc') ?></button>
  </div>
</div>
<p class="muted advisor-lede"><?= te('advisor.lede') ?></p>

<?php if ($attention === []): ?>
  <p class="advisor-empty"><?= te('advisor.empty') ?></p>
<?php endif; ?>

<?php foreach ($attention as $owner => $rows): ?>
  <section class="advisor-group">
    <h2 class="advisor-group-title"><?= e(AdvisorItems::ownerLabel((string)$owner)) ?></h2>
    <ul class="advisor-list">
      <?php foreach ($rows as $item): ?>
        <?= View::capture('_item', ['item' => $item, 'canManage' => $canManage, 'mode' => 'active'], 'advisor') ?>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endforeach; ?>

<?php if ($okItems !== []): ?>
  <details class="advisor-fold">
    <summary><?= te('advisor.fold.ok', ['n' => (string)count($okItems)]) ?></summary>
    <ul class="advisor-list">
      <?php foreach ($okItems as $item): ?>
        <?= View::capture('_item', ['item' => $item, 'canManage' => $canManage, 'mode' => 'active'], 'advisor') ?>
      <?php endforeach; ?>
    </ul>
  </details>
<?php endif; ?>

<?php if ($snoozed !== []): ?>
  <details class="advisor-fold">
    <summary><?= te('advisor.fold.snoozed', ['n' => (string)count($snoozed)]) ?></summary>
    <ul class="advisor-list">
      <?php foreach ($snoozed as $item): ?>
        <?= View::capture('_item', ['item' => $item, 'canManage' => $canManage, 'mode' => 'snoozed'], 'advisor') ?>
      <?php endforeach; ?>
    </ul>
  </details>
<?php endif; ?>

<?php if ($hidden !== []): ?>
  <details class="advisor-fold">
    <summary><?= te('advisor.fold.hidden', ['n' => (string)count($hidden)]) ?></summary>
    <ul class="advisor-list">
      <?php foreach ($hidden as $item): ?>
        <?= View::capture('_item', ['item' => $item, 'canManage' => $canManage, 'mode' => 'hidden'], 'advisor') ?>
      <?php endforeach; ?>
    </ul>
  </details>
<?php endif; ?>

<?= View::capture('_longjob_panel', [
    'longjobId' => 'advisor-job',
    'longjobTitle' => t('advisor.btn.recalc'),
    'longjobDualBars' => false,
    'longjobShowBytes' => false,
], 'core') ?>
<script>
window.ADVISOR_I18N = <?= json_encode([
    'title' => t('advisor.btn.recalc'),
    'starting' => t('core.longjob.starting'),
    'badJson' => t('core.longjob.bad_json'),
    'eta' => t('core.longjob.eta'),
    'doneTitle' => t('core.longjob.done_title'),
    'errorTitle' => t('core.longjob.error_title'),
    'cancelledTitle' => t('core.longjob.cancelled_title'),
], JSON_UNESCAPED_UNICODE) ?>;
window.ADVISOR_CSRF = <?= json_encode(class_exists('Csrf', false) ? Csrf::token() : '', JSON_UNESCAPED_UNICODE) ?>;
</script>
