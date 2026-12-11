<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $q */
/** @var int $userId */
/** @var int $sign */
/** @var int $idType */
/** @var int $direction */
/** @var int $year */
/** @var int $month */
/** @var list<int> $years */
/** @var list<int> $availableMonths */
/** @var list<int> $periodTypes */
/** @var array<int,string> $staff */
/** @var array<int,string> $staffFilter */
/** @var list<array<string,mixed>> $schedule */
/** @var array<int,array{left:int,unpaid:int}> $scheduleSummary */
/** @var bool $canSeeOthers */
/** @var bool $canEdit */
/** @var string $sort */
/** @var string $dir */
/** @var int $page */
/** @var int $perPage */
/** @var bool $showAll */
/** @var array $filters */
/** @var array|null $bulkFlash */
/** @var array<int,list<array<string,mixed>>> $intersections */
/** @var array|null $balance */
/** @var string $flash */
/** @var string $flashWarn */
$path = '/vacations';
$listId = 'vacations';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
$bulk = !empty($canSeeOthers);
$colSpan = ($canSeeOthers ? 9 : 7) + ($bulk ? BulkActions::colSpanExtra($listId) : 0);$actionUrl = ListQuery::url($path, $filters, []);
$months = [];
foreach ($availableMonths ?? range(1, 12) as $m) {
    $m = (int)$m;
    if ($m >= 1 && $m <= 12) {
        $months[$m] = t('vacations.month.' . $m);
    }
}
$today = (int)mktime(0, 0, 0);
$me = Auth::userId();
// Row sign/withdraw forms live outside the bulk form: its submit guard cancels any
// submit while no bulk action is chosen, which silently swallowed the row buttons.
$rowForms = '';
?>
<section class="page-head">
  <div class="page-head-row">
    <div></div>
    <div class="page-actions">
      <a class="btn-primary" href="/vacations/book"><?= te('vacations.wizard.cta') ?></a>
      <?php if ($canEdit): ?>
        <a class="btn-secondary" href="/vacations/new"><?= te('core.common.add') ?></a>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php if ($flash !== ''): ?><div class="flash flash-ok"><?= e($flash) ?></div><?php endif; ?>
<?php if ($flashWarn !== ''): ?><div class="flash flash-warn"><?= e($flashWarn) ?></div><?php endif; ?>
<?php if (!empty($bulkFlash)): ?>
  <?= BulkActions::flashHtml($bulkFlash) ?>
<?php endif; ?>

<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('vacations.list.search_placeholder') ?>" data-filter-debounce>
  <?php if ($canSeeOthers): ?>
  <label><?= te('vacations.list.filter_user') ?>
    <select name="user_id">
      <option value="0"><?= te('vacations.list.filter_all') ?></option>
      <?php foreach ($staffFilter as $sid => $sname): ?>
        <option value="<?= (int)$sid ?>"<?= (int)$userId === (int)$sid ? ' selected' : '' ?>><?= e($sname) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php endif; ?>
  <label><?= te('vacations.list.filter_year') ?>
    <select name="year">
      <option value=""><?= te('vacations.list.year_all') ?></option>
      <?php foreach ($years as $y): ?>
        <option value="<?= (int)$y ?>"<?= (int)$year === (int)$y ? ' selected' : '' ?>><?= (int)$y ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('vacations.list.filter_month') ?>
    <select name="month">
      <option value=""><?= te('vacations.list.month_all') ?></option>
      <?php foreach ($months as $m => $mlabel): ?>
        <option value="<?= (int)$m ?>"<?= (int)$month === (int)$m ? ' selected' : '' ?>><?= e($mlabel) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php if ($canSeeOthers): ?>
  <label><?= te('vacations.list.filter_direction') ?>
    <select name="direction">
      <option value="0"><?= te('vacations.list.filter_all') ?></option>
      <option value="1"<?= (int)$direction === 1 ? ' selected' : '' ?>><?= te('vacations.dir.1') ?></option>
      <option value="-1"<?= (int)$direction === -1 ? ' selected' : '' ?>><?= te('vacations.dir.-1') ?></option>
    </select>
  </label>
  <label><?= te('vacations.list.filter_type') ?>
    <select name="id_type">
      <option value="0"><?= te('vacations.list.filter_all') ?></option>
      <?php foreach ($periodTypes as $tid): ?>
        <option value="<?= (int)$tid ?>"<?= (int)$idType === (int)$tid ? ' selected' : '' ?>><?= e(VacationsRepository::typeLabel((int)$tid)) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php endif; ?>
  <label><?= te('vacations.list.filter_sign') ?>
    <select name="sign">
      <option value="0"><?= te('vacations.list.sign_any') ?></option>
      <option value="1"<?= (int)$sign === 1 ? ' selected' : '' ?>><?= te('vacations.list.sign_pending') ?></option>
      <option value="2"<?= (int)$sign === 2 ? ' selected' : '' ?>><?= te('vacations.list.sign_done') ?></option>
    </select>
  </label>
</form>

<?php if (!empty($balance)): ?>
<p class="vac-balance">
  <?= te('vacations.list.balance', [
      'year' => (int)$balance['year'],
      'planned' => (int)$balance['planned'],
      'left' => (int)$balance['left'],
      'limit' => (int)$balance['limit'],
  ]) ?>
  <?php if ($canSeeOthers && (int)$balance['user_id'] !== $me): ?>
    <span class="muted">· <?= e((string)($staff[(int)$balance['user_id']] ?? '')) ?></span>
  <?php endif; ?>
</p>
<?php endif; ?>

<?= $pager ?>

<?php
$bulkOpen = $bulk ? BulkActions::beginForm($listId, $actionUrl) : '';
$bulk = $bulkOpen !== '';
?>
<?php if ($bulk): ?>
<?= $bulkOpen ?>
<?= BulkActions::bar($listId) ?>
<?php else: ?>
<form method="post" action="<?= e($path) ?>">
<?php endif; ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?php if ($bulk): ?><?= BulkActions::th($listId) ?><?php endif; ?>
        <?= ListQuery::sortTh('ID', 'id', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('vacations.col.user'), 'user', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('vacations.col.type'), 'type', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('vacations.col.start'), 'start', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('vacations.col.end'), 'end', $sort, $dir, $path, $filters) ?>
        <th><?= te('vacations.col.days') ?></th>
        <?php if ($canSeeOthers): ?>
        <th><?= te('vacations.col.paid_unpaid') ?></th>
        <th><?= te('vacations.col.descr') ?></th>
        <?php endif; ?>
        <th><?= te('vacations.col.sign') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $r):
        $rid = (int)$r['id'];
        $isNow = (int)$r['dt_start'] > 0 && $today >= (int)$r['dt_start'] && $today <= (int)$r['dt_end'];
        $hits = $intersections[$rid] ?? [];
        $isPaid = (int)$r['id_type'] === 1;
        $mine = (int)$r['user_id'] === $me;
        $canSignRow = (int)$r['sign_req'] === 1 && (int)$r['user_sign'] < 1
            && ($mine || ($canSeeOthers && Auth::can('vacations.edit')));
        if ($canSignRow) {
            $rowForms .= '<form id="vac-sign-' . $rid . '" method="post" action="/vacations/' . $rid . '/sign" hidden>'
                . '<input type="hidden" name="return" value="' . e($actionUrl) . '">'
                . '</form>';
        }
        if (VacationsRepository::canWithdraw($r)) {
            $rowForms .= '<form id="vac-withdraw-' . $rid . '" method="post" action="/vacations/' . $rid . '/withdraw" hidden>'
                . '<input type="hidden" name="return" value="' . e($actionUrl) . '">'
                . '</form>';
        }
        ?>
      <tr>
        <?php if ($bulk): ?><?= BulkActions::td($listId, $rid) ?><?php endif; ?>
        <td class="muted">
          <?php if ($canEdit): ?>
            <a href="/vacations/<?= $rid ?>/edit"><?= $rid ?></a>
          <?php else: ?>
            <?= $rid ?>
          <?php endif; ?>
        </td>
        <td><?= e((string)($staff[(int)$r['user_id']] ?? ('#' . (int)$r['user_id']))) ?></td>
        <td><?= e(VacationsRepository::typeLabel((int)$r['id_type'])) ?>
          <?php if ($canSeeOthers): ?>
          <span class="muted">· <?= e(VacationsRepository::directionLabel((int)$r['direction'])) ?></span>
          <?php endif; ?>
        </td>
        <td>
          <?= (int)$r['dt_start'] > 0 ? e(date('d.m.Y', (int)$r['dt_start'])) : '—' ?>
          <?php if ($isNow): ?><span class="vac-now"><?= te('vacations.list.now') ?></span><?php endif; ?>
          <?php if ($isPaid): ?>
            <?php if ($hits): ?>
              <div class="vac-intersect is-conflict"><strong><?= te('vacations.list.intersections') ?></strong>
                <?php foreach ($hits as $h): ?>
                  <div>
                    <?= e(date('d.m.Y', (int)$h['dt_start']) . ' – ' . date('d.m.Y', (int)$h['dt_end'])) ?>
                    <?= e((string)($staff[(int)$h['user_id']] ?? ('#' . (int)$h['user_id']))) ?>
                    <?php if ($canEdit): ?>
                      <a href="/vacations/<?= (int)$h['id'] ?>/edit">#<?= (int)$h['id'] ?></a>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <div class="vac-intersect is-clear"><?= te('vacations.list.no_intersections') ?></div>
            <?php endif; ?>
          <?php endif; ?>
        </td>
        <td><?= (int)$r['dt_end'] > 0 ? e(date('d.m.Y', (int)$r['dt_end'])) : '—' ?></td>
        <td><?= (int)$r['days_long'] ?></td>
        <?php if ($canSeeOthers): ?>
        <td><?= (int)$r['days_paid'] ?> / <?= (int)$r['days_unpaid'] ?></td>
        <td class="muted"><?= e((string)$r['descr']) ?></td>
        <?php endif; ?>
        <td>
          <?= e(VacationsRepository::signLabel($r)) ?>
          <?php if ((int)$r['sign_req'] === 1 && (int)$r['user_sign'] > 1000000): ?>
            <span class="muted">(<?= e(date('d.m.Y', (int)$r['user_sign'])) ?>)</span>
          <?php endif; ?>
          <?php if ($canSignRow): ?>
            <button class="btn-secondary" type="submit" form="vac-sign-<?= $rid ?>"><?= te('vacations.list.sign') ?></button>
          <?php endif; ?>
          <?php if (VacationsRepository::canWithdraw($r)): ?>
            <button class="btn-secondary" type="submit" form="vac-withdraw-<?= $rid ?>"
                    onclick="return confirm(<?= e(json_encode(t('vacations.list.withdraw_confirm'), JSON_UNESCAPED_UNICODE)) ?>);"><?= te('vacations.list.withdraw') ?></button>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$items): ?>
      <tr><td colspan="<?= (int)$colSpan ?>" class="muted"><?= te('vacations.list.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?php if ($bulk): ?><?= BulkActions::endForm($listId) ?><?php else: ?></form><?php endif; ?>
<?= $rowForms ?>

<?= $pager ?>

<?php if ((int)$year > 0 && !empty($schedule)): ?>
<section class="vac-schedule">
  <h2><?= te('vacations.schedule.title', ['year' => (int)$year]) ?></h2>
  <div class="table-wrap">
    <table class="data">
      <thead>
        <tr>
          <th><?= te('vacations.schedule.col_fio') ?></th>
          <th><?= te('vacations.schedule.col_period') ?></th>
          <th><?= te('vacations.schedule.col_days') ?></th>
          <th><?= te('vacations.col.descr') ?></th>
          <th><?= te('vacations.schedule.col_summary') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($schedule as $idx => $sr):
          $suid = (int)$sr['user_id'];
          $isEmpty = !empty($sr['_empty']);
          $periodText = $isEmpty
              ? '—'
              : (((int)$sr['dt_start'] > 0 ? date('d.m.Y', (int)$sr['dt_start']) : '—')
                  . ' – '
                  . ((int)$sr['dt_end'] > 0 ? date('d.m.Y', (int)$sr['dt_end']) : '—'));
          $isLastForUser = !isset($schedule[$idx + 1]) || (int)$schedule[$idx + 1]['user_id'] !== $suid;
          if (!$isLastForUser) {
              $sumText = '—';
          } else {
              $info = $scheduleSummary[$suid] ?? ['left' => 0, 'unpaid' => 0];
              $leftDays = (int)$info['left'];
              $unpaidDays = (int)$info['unpaid'];
              $netLeft = $leftDays - $unpaidDays;
              if ($leftDays < 0 && $unpaidDays > 0) {
                  $sumText = t('vacations.schedule.summary_over_with_unpaid', ['n' => abs($netLeft), 'u' => $unpaidDays]);
              } elseif ($leftDays < 0) {
                  $sumText = t('vacations.schedule.summary_over', ['n' => abs($leftDays)]);
              } elseif ($netLeft < 0) {
                  $sumText = t('vacations.schedule.summary_over_unpaid', ['n' => abs($netLeft)]);
              } elseif ($leftDays === 0) {
                  $sumText = t('vacations.schedule.summary_zero');
              } else {
                  $sumText = t('vacations.schedule.summary_left', ['n' => $leftDays]);
              }
          }
          ?>
        <tr>
          <td><?= e((string)($staff[$suid] ?? ('#' . $suid))) ?></td>
          <td><?= e($periodText) ?></td>
          <td><?= $isEmpty ? '—' : (int)$sr['days_long'] ?></td>
          <td><?= $isEmpty ? '—' : e((string)$sr['descr']) ?></td>
          <td><?= e($sumText) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>
