<?php
declare(strict_types=1);

/** @var string $path */
/** @var string $day */
/** @var ?string $prevDay */
/** @var ?string $nextDay */
/** @var string $today */
/** @var bool $isToday */
/** @var bool $staleVsToday */
/** @var bool $showZeros */
/** @var int $hiddenZeroCount */
/** @var list<array<string,mixed>> $rows */
/** @var array{matched:int,in_progress:int,missing:int,stale?:int} $summary */
/** @var bool $showCreateTodayCta */
/** @var bool $canRecon */
/** @var bool $canEdit */
/** @var bool $canPeriodLock */
/** @var string $flashError */
$canPeriodLock = !empty($canPeriodLock);

$navQ = static function (string $dayYmd) use ($showZeros): array {
    $q = ['day' => $dayYmd];
    if (!empty($showZeros)) {
        $q['show_zeros'] = '1';
    }
    return $q;
};
$urlPrev = $prevDay !== null && $prevDay !== '' ? ListQuery::url($path, $navQ($prevDay), []) : '';
$urlNext = $nextDay !== null && $nextDay !== '' ? ListQuery::url($path, $navQ($nextDay), []) : '';
$urlToday = ListQuery::url($path, $navQ($today), []);
$urlShowZeros = ListQuery::url($path, ['day' => $day, 'show_zeros' => '1'], []);
$urlHideZeros = ListQuery::url($path, ['day' => $day], []);
$dayLabel = date('d.m.Y', strtotime($day) ?: time());
$formAction = ListQuery::url($path, $navQ($day), []);
$cashOpenBtn = '<button type="button" class="btn-ghost recons-cash-open" data-cash-open'
    . ' title="' . te('recons.cash.open') . '" aria-label="' . te('recons.cash.open') . '">'
    . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
    . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
    . '<rect x="4" y="2" width="16" height="20" rx="2"/>'
    . '<line x1="8" y1="6" x2="16" y2="6"/>'
    . '<line x1="8" y1="10" x2="8" y2="10.01"/>'
    . '<line x1="12" y1="10" x2="12" y2="10.01"/>'
    . '<line x1="16" y1="10" x2="16" y2="10.01"/>'
    . '<line x1="8" y1="14" x2="8" y2="14.01"/>'
    . '<line x1="12" y1="14" x2="12" y2="14.01"/>'
    . '<line x1="16" y1="14" x2="16" y2="14.01"/>'
    . '<line x1="8" y1="18" x2="8" y2="18.01"/>'
    . '<line x1="12" y1="18" x2="16" y2="18"/>'
    . '</svg></button>';

$pagerAttrs = '';
if ($urlPrev !== '') {
    $pagerAttrs .= ' data-pager-prev="' . e($urlPrev) . '"';
}
if ($urlNext !== '') {
    $pagerAttrs .= ' data-pager-next="' . e($urlNext) . '"';
}
?>
<nav class="pager date-day-nav recons-day-nav" aria-label="<?= te('recons.day.nav_aria') ?>"<?= $pagerAttrs ?>>
  <?php if ($urlPrev !== ''): ?>
    <a class="btn-secondary" href="<?= e($urlPrev) ?>" title="<?= te('recons.day.prev') ?>">‹</a>
  <?php else: ?>
    <span class="btn-secondary recons-nav-disabled" aria-disabled="true">‹</span>
  <?php endif; ?>
  <strong><?= e($dayLabel) ?><?php if (!empty($staleVsToday)): ?><span class="recons-stale-mark" title="<?= te('recons.day.stale_title') ?>">*</span><?php endif; ?></strong>
  <?php if ($urlNext !== ''): ?>
    <a class="btn-secondary" href="<?= e($urlNext) ?>" title="<?= te('recons.day.next') ?>">›</a>
  <?php else: ?>
    <span class="btn-secondary recons-nav-disabled" aria-disabled="true">›</span>
  <?php endif; ?>
  <?php if (!$isToday): ?>
    <a class="btn-secondary" href="<?= e($urlToday) ?>"><?= te('recons.day.today') ?></a>
  <?php endif; ?>
  <span class="muted recons-day-nav-hint"><?= te('recons.day.keyboard') ?></span>
</nav>
<?php if (!empty($staleVsToday)): ?>
  <p class="recons-stale-note"><?= te('recons.day.stale_note') ?></p>
<?php endif; ?>

<?php if ($flashError !== ''): ?>
  <p class="flash flash-error"><?= e($flashError) ?></p>
<?php endif; ?>

<?php if ($showCreateTodayCta): ?>
  <div class="recons-cta">
    <?= te('recons.day.cta_banner', ['day' => $dayLabel]) ?>
    <a class="btn" href="<?= e($urlToday) ?>"><?= te('recons.day.cta_create') ?></a>
  </div>
<?php endif; ?>

<div class="recons-summary">
  <span class="recons-summary-matched"><?= te('recons.day.summary_matched', ['n' => (string)(int)$summary['matched']]) ?></span>
  <span class="recons-summary-progress"><?= te('recons.day.summary_progress', ['n' => (string)(int)$summary['in_progress']]) ?></span>
  <span class="recons-summary-missing"><?= te('recons.day.summary_missing', ['n' => (string)(int)$summary['missing']]) ?></span>
  <?php if ((int)($summary['stale'] ?? 0) > 0): ?>
    <span class="recons-summary-stale"><?= te('recons.day.summary_stale', ['n' => (string)(int)$summary['stale']]) ?></span>
  <?php endif; ?>
  <?php if (!empty($showZeros)): ?>
    <a class="btn-secondary" href="<?= e($urlHideZeros) ?>"><?= te('recons.day.hide_zeros') ?></a>
  <?php elseif ($hiddenZeroCount > 0): ?>
    <a class="btn-secondary" href="<?= e($urlShowZeros) ?>"><?= te('recons.day.show_zeros', ['n' => (string)$hiddenZeroCount]) ?></a>
  <?php endif; ?>
</div>

<?php if (!$rows): ?>
  <p class="muted"><?= te('recons.day.empty_accounts') ?></p>
<?php else: ?>
<div class="table-wrap">
<table class="recons-table">
  <thead>
    <tr>
      <th><?= te('recons.day.col.account') ?></th>
      <th><?= te('recons.day.col.bank') ?></th>
      <th><?= te('recons.day.col.system') ?></th>
      <th><?= te('recons.day.col.delta') ?></th>
      <th><?= te('recons.day.col.status') ?></th>
      <th><?= te('recons.day.col.actions') ?></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($rows as $row): ?>
    <?php
      $aid = (int)$row['account_id'];
      $status = (string)$row['status'];
      $rid = (int)$row['recon_id'];
      $delta = $row['delta'];
      $deltaClass = '';
      if ($delta !== null) {
          $deltaClass = abs((float)$delta) < 0.005 ? 'recons-delta-ok' : 'recons-delta-bad';
      }
      $rowClass = !empty($row['enabled']) ? '' : 'recons-disabled-account';
      $fidSave = 'recons-save-' . $aid;
      $fidUpd = 'recons-upd-' . $aid;
      $fidDel = 'recons-del-' . $aid;
      $system = $row['system_balance'];
      $stale = !empty($row['stale']);
      $periodLocked = !empty($row['period_locked']);
      $deltaOk = $delta !== null && abs((float)$delta) < 0.005;
      $canToggleLock = $canPeriodLock && $rid > 0;
      $canSetLock = $canToggleLock && ($periodLocked || $deltaOk);
      $staleTitle = $stale
          ? te('recons.day.stale_row_title', [
              'live' => number_format((float)($row['live_today'] ?? 0), 2, '.', ' '),
          ])
          : '';
      if ($stale) {
          $rowClass = trim($rowClass . ' recons-row-stale');
      }
    ?>
    <tr class="<?= e($rowClass) ?>">
      <td>
        <a href="<?= e('/ledger/moves?account_id=' . $aid) ?>"><?= e((string)$row['account_name']) ?></a>
        <?php if ($stale): ?>
          <span class="recons-stale-mark" title="<?= e($staleTitle) ?>">*</span>
        <?php endif; ?>
        <?php if ($periodLocked): ?>
          <span class="ledger-period-locked-badge"><?= te('ledger.period_lock.badge') ?></span>
        <?php endif; ?>
      </td>
      <td class="recons-num">
        <?php if ($canEdit && !$periodLocked): ?>
          <?php if ($status === 'missing'): ?>
            <form id="<?= e($fidSave) ?>" method="post" action="<?= e($formAction) ?>" class="recons-row-form">
              <input type="hidden" name="recon_action" value="save">
              <input type="hidden" name="recon_account_id" value="<?= $aid ?>">
              <input name="bank_balance" inputmode="decimal" size="12"
                     placeholder="<?= te('recons.day.bank_placeholder') ?>"
                     data-ledger-bank-normalize autocomplete="off">
              <?= $cashOpenBtn ?>
              <button type="submit" class="btn-secondary"><?= te('recons.day.save') ?></button>
            </form>
          <?php else: ?>
            <form id="<?= e($fidUpd) ?>" method="post" action="<?= e($formAction) ?>" class="recons-row-form">
              <input type="hidden" name="recon_action" value="update">
              <input type="hidden" name="recon_account_id" value="<?= $aid ?>">
              <input type="hidden" name="recon_id" value="<?= $rid ?>">
              <input name="bank_balance" inputmode="decimal" size="12"
                     value="<?= e(number_format((float)$row['bank_balance'], 2, '.', '')) ?>"
                     data-ledger-bank-normalize autocomplete="off">
              <?= $cashOpenBtn ?>
              <button type="submit" class="btn-secondary"><?= te('recons.day.save') ?></button>
            </form>
          <?php endif; ?>
        <?php elseif ($row['bank_balance'] !== null): ?>
          <?= e(number_format((float)$row['bank_balance'], 2, '.', ' ')) ?>
        <?php else: ?>
          <span class="muted">—</span>
        <?php endif; ?>
      </td>
      <td class="recons-num">
        <?php if ($system !== null): ?>
          <?= e(number_format((float)$system, 2, '.', ' ')) ?>
          <?php if ($stale): ?>
            <span class="recons-stale-mark" title="<?= e($staleTitle) ?>">*</span>
          <?php endif; ?>
        <?php else: ?>
          <span class="muted">—</span>
        <?php endif; ?>
      </td>
      <td class="recons-num">
        <?php if ($delta !== null): ?>
          <span class="<?= e($deltaClass) ?>"><?= e(number_format((float)$delta, 2, '.', ' ')) ?></span>
        <?php else: ?>
          <span class="muted">—</span>
        <?php endif; ?>
      </td>
      <td>
        <span class="recons-status-<?= e($status) ?>"><?= te('recons.day.status.' . $status) ?></span>
      </td>
      <td>
        <div class="recons-actions">
          <a class="btn-secondary" href="<?= e('/ledger/moves?account_id=' . $aid) ?>"><?= te('recons.day.link_moves') ?></a>
          <?php if ($canEdit && $status !== 'missing' && !$periodLocked): ?>
            <form id="<?= e($fidDel) ?>" method="post" action="<?= e($formAction) ?>" class="recons-row-form">
              <input type="hidden" name="recon_action" value="delete">
              <input type="hidden" name="recon_account_id" value="<?= $aid ?>">
              <input type="hidden" name="recon_id" value="<?= $rid ?>">
              <button type="submit" class="btn-secondary" title="<?= te('recons.day.delete') ?>">✕</button>
            </form>
          <?php endif; ?>
          <?php if ($canToggleLock): ?>
            <?php $fidLock = 'recons-lock-' . $aid; ?>
            <form id="<?= e($fidLock) ?>" method="post" action="<?= e($formAction) ?>" class="recons-row-form">
              <input type="hidden" name="recon_action" value="period_lock">
              <input type="hidden" name="recon_account_id" value="<?= $aid ?>">
              <input type="hidden" name="recon_id" value="<?= $rid ?>">
              <label class="check ledger-period-lock" title="<?= $canSetLock ? te('ledger.period_lock.label') : te('ledger.period_lock.need_zero') ?>">
                <input type="checkbox" name="period_locked" value="1"
                       <?= $periodLocked ? ' checked' : '' ?>
                       <?= $canSetLock ? '' : ' disabled' ?>
                       onchange="var f=this.form; if(f){ if(!this.checked){ var h=document.createElement('input'); h.type='hidden'; h.name='period_locked'; h.value='0'; f.appendChild(h);} f.submit(); }">
                <?= te('ledger.period_lock.short') ?>
              </label>
            </form>
          <?php endif; ?>
        </div>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($canEdit): ?>
<?php
$cashDenoms = [5000, 2000, 1000, 500, 200, 100, 50, 10, 5, 2, 1, 0.5];
?>
<section class="recons-cash-calc" data-recons-cash-calc hidden>
  <div class="recons-cash-calc-head">
    <h2 class="recons-cash-calc-title"><?= te('recons.cash.title') ?></h2>
    <button type="button" class="btn-danger" data-cash-clear hidden><?= te('recons.cash.clear') ?></button>
  </div>
  <table class="recons-cash-table">
    <thead>
      <tr>
        <th><?= te('recons.cash.col.denom') ?></th>
        <th></th>
        <th><?= te('recons.cash.col.qty') ?></th>
        <th></th>
        <th><?= te('recons.cash.col.line') ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($cashDenoms as $denom): ?>
        <?php
          $denomLabel = $denom < 1
              ? number_format((float)$denom, 2, '.', '')
              : number_format((float)$denom, $denom == (int)$denom ? 0 : 2, '.', ' ');
        ?>
        <tr data-cash-row data-denom="<?= e((string)$denom) ?>">
          <td class="recons-num"><?= e($denomLabel) ?></td>
          <td class="recons-cash-op">×</td>
          <td>
            <input type="text" inputmode="numeric" value="0" size="6"
                   data-cash-qty autocomplete="off" aria-label="<?= te('recons.cash.qty_aria', ['d' => $denomLabel]) ?>">
          </td>
          <td class="recons-cash-op">=</td>
          <td class="recons-num" data-cash-line>0.00</td>
        </tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr>
        <td colspan="4" class="recons-cash-total-label"><?= te('recons.cash.total') ?></td>
        <td class="recons-num recons-cash-total" data-cash-total>0.00</td>
      </tr>
    </tfoot>
  </table>
</section>
<?php endif; ?>
