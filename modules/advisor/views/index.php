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
$tab = (string)($tab ?? 'attention');
$healthChecks = is_array($adv['health_checks'] ?? null) ? $adv['health_checks'] : [];

// Tab «Needs attention» = danger + warn (+ ok fold); tab «Tips» = info. Snoozed/hidden follow the same split.
$tabSev = $tab === 'tips' ? ['info'] : ['danger', 'warn'];
$inTab = static function (array $it) use ($tabSev): bool {
    return in_array((string)($it['severity'] ?? ''), $tabSev, true);
};
$attention = [];
$okItems = [];
foreach ($adv['items'] as $it) {
    if ($it['severity'] === 'ok') {
        if ($tab === 'attention') {
            $okItems[] = $it;
        }
    } elseif ($inTab($it)) {
        $attention[(string)$it['owner']][] = $it;
    }
}
$hidden = array_values(array_filter($adv['hidden'], $inTab));
$snoozed = array_values(array_filter($adv['snoozed'], $inTab));
$nAttention = (int)($counts['danger'] ?? 0) + (int)($counts['warn'] ?? 0);
$nTips = (int)($counts['info'] ?? 0);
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
  <?php if ($tab === 'attention'): ?>
  <div class="page-actions">
    <button type="button" class="btn-primary" data-advisor-recalc><?= te('advisor.btn.recalc') ?></button>
  </div>
  <?php endif; ?>
</div>
<p class="muted advisor-lede"><?= te('advisor.lede') ?></p>

<nav class="advisor-tabs" aria-label="<?= te('advisor.menu.list') ?>">
  <a href="/advisor"<?= $tab === 'attention' ? ' aria-current="page"' : '' ?>><?= te('advisor.tab.attention') ?> <span class="muted">(<?= $nAttention ?>)</span></a>
  <a href="/advisor?tab=tips"<?= $tab === 'tips' ? ' aria-current="page"' : '' ?>><?= te('advisor.tab.tips') ?> <span class="muted">(<?= $nTips ?>)</span></a>
  <a href="/advisor?tab=changes"<?= $tab === 'changes' ? ' aria-current="page"' : '' ?>><?= te('advisor.tab.changes') ?></a>
  <?php if (!empty($secOn) && Auth::can('security.view')): ?>
  <a href="/advisor?tab=measures"<?= $tab === 'measures' ? ' aria-current="page"' : '' ?>><?= te('advisor.tab.measures') ?></a>
  <a href="/advisor?tab=audit"<?= $tab === 'audit' ? ' aria-current="page"' : '' ?>><?= te('advisor.tab.audit') ?></a>
  <a href="/advisor?tab=access"<?= $tab === 'access' ? ' aria-current="page"' : '' ?>><?= te('advisor.tab.access') ?></a>
  <?php endif; ?>
</nav>

<?php if (in_array($tab, ['measures', 'audit', 'access'], true)): ?>
  <?= (string)($hubHtml ?? '') ?>
<?php elseif ($tab === 'changes'): ?>
  <?= View::capture('_changes', ['journal' => $journal, 'period' => $period, 'area' => $area], 'advisor') ?>
<?php else: ?>

<?php if ($attention === []): ?>
  <p class="advisor-empty"><?= te($tab === 'tips' ? 'advisor.empty_tips' : 'advisor.empty') ?></p>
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

<?php if ($tab === 'attention' && $healthChecks !== []): ?>
  <?= View::capture('_checks', ['checks' => $healthChecks, 'health' => $adv['health'] ?? []], 'advisor') ?>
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
<?php endif; ?>
