<?php
declare(strict_types=1);
/** @var array<string,mixed> $state */
/** @var array<int,string> $staff */
/** @var bool $canSeeOthers */
/** @var list<int> $years */
/** @var string $error */
$year = (int)$state['year'];
$userId = (int)$state['user_id'];
$left = (int)$state['left'];
$len = (int)$state['len'];
$lengths = $state['lengths'];
$windows = $state['windows'];
$closed = $state['closed'];

$byMonth = [];
foreach ($windows as $w) {
    $key = date('Y-n', (int)$w['start']);
    $byMonth[$key][] = $w;
}
$userName = (string)($staff[$userId] ?? ('#' . $userId));
?>
<section class="page-head">
  <p class="lede"><?= te('vacations.wizard.lede', ['limit' => (int)$state['limit']]) ?></p>
</section>

<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form class="filters" method="get" action="/vacations/book" data-auto-filter>
  <?php if ($canSeeOthers): ?>
  <label><?= te('vacations.col.user') ?>
    <select name="user_id">
      <?php foreach ($staff as $sid => $sname): ?>
        <option value="<?= (int)$sid ?>"<?= $userId === (int)$sid ? ' selected' : '' ?>><?= e($sname) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php endif; ?>
  <label><?= te('vacations.list.filter_year') ?>
    <select name="year">
      <?php foreach ($years as $y): ?>
        <option value="<?= (int)$y ?>"<?= $year === (int)$y ? ' selected' : '' ?>><?= (int)$y ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php if ($lengths): ?>
  <label class="vac-len">
    <span><?= te('vacations.wizard.length') ?>: <strong data-vac-len-out><?= e(t('vacations.wizard.length_opt', ['n' => $len])) ?></strong></span>
    <input type="range" name="len" step="1" value="<?= $len ?>"
           min="<?= (int)$state['min_len'] ?>" max="<?= (int)$state['max_len'] ?>"
           data-vac-len data-filter-change data-allowed="<?= e(implode(',', array_map('intval', $lengths))) ?>"
           data-unit="<?= e(t('vacations.wizard.length_opt', ['n' => '{n}'])) ?>"
           <?= count($lengths) < 2 ? ' disabled' : '' ?>>
    <?php if (count($lengths) > 1): ?>
      <span class="muted vac-len-range"><?= te('vacations.wizard.length_range', ['min' => (int)$state['min_len'], 'max' => (int)$state['max_len']]) ?></span>
    <?php endif; ?>
  </label>
  <?php if (count($lengths) < 2): ?><input type="hidden" name="len" value="<?= $len ?>"><?php endif; ?>
  <?php endif; ?>
</form>

<p class="vac-balance">
  <?= te('vacations.wizard.left', ['left' => $left, 'limit' => (int)$state['limit']]) ?>
</p>
<?php if ($left > 0): ?>
<p class="muted"><?= te('vacations.wizard.min_rule', ['min' => (int)$state['min_days']]) ?></p>
<?php endif; ?>

<?php if ($left < 1): ?>
  <div class="flash flash-ok"><?= te('vacations.wizard.all_booked') ?></div>
<?php elseif (!$windows): ?>
  <div class="flash flash-warn"><?= te('vacations.wizard.no_windows') ?></div>
<?php else: ?>
  <p><?= te('vacations.wizard.searching', ['n' => $len]) ?></p>
  <form method="post" action="/vacations/book" id="vacBookForm" class="vac-book-form"
        data-vac-user="<?= e($userName) ?>">
    <input type="hidden" name="year" value="<?= $year ?>">
    <input type="hidden" name="user_id" value="<?= $userId ?>">
    <input type="hidden" name="len" value="<?= $len ?>">
    <h2><?= te('vacations.wizard.pick') ?></h2>
    <select name="slot" id="vacBookSelect" required>
      <?php foreach ($byMonth as $key => $ws):
          $first = (int)$ws[0]['start'];
          ?>
        <optgroup label="<?= e(t('vacations.month.' . (int)date('n', $first)) . ' ' . date('Y', $first)) ?>">
          <?php foreach ($ws as $w): ?>
            <option value="<?= e(VacationsWizard::slotValue((int)$w['start'], (int)$w['end'])) ?>">
              <?= e(date('d.m.Y', (int)$w['start']) . ' – ' . date('d.m.Y', (int)$w['end'])) ?>
            </option>
          <?php endforeach; ?>
        </optgroup>
      <?php endforeach; ?>
    </select>
    <button class="btn-primary" type="button" data-vac-ask><?= te('vacations.wizard.book') ?></button>
  </form>

  <dialog id="vacConfirm" class="vac-confirm">
    <p><?= te('vacations.wizard.confirm') ?></p>
    <p class="vac-confirm-dates" id="vacConfirmDates"></p>
    <p class="muted"><?= te('vacations.wizard.confirm_hint') ?></p>
    <div class="page-actions">
      <button class="btn-primary" type="button" data-vac-yes><?= te('vacations.wizard.confirm_yes') ?></button>
      <button class="btn-secondary" type="button" data-vac-no><?= te('core.common.cancel') ?></button>
    </div>
  </dialog>
<?php endif; ?>

<?php if ($closed): ?>
<h3><?= te('vacations.wizard.closed') ?></h3>
<ul class="vac-closed">
  <?php foreach ($closed as $c): ?>
    <li>
      <?= e(date('d.m.Y', (int)$c['start']) . ' – ' . date('d.m.Y', (int)$c['end'])) ?>
      [<?= (int)$c['days'] ?> <?= te('vacations.wizard.days_short') ?>]
      <?php if ($c['kind'] === 'leave'): ?>
        <?= e((string)($staff[(int)$c['user_id']] ?? ('#' . (int)$c['user_id']))) ?> ·
        <span class="muted"><?= te('vacations.wizard.closed_leave') ?></span>
      <?php else: ?>
        <span class="muted"><?= e((string)$c['label']) ?></span>
      <?php endif; ?>
    </li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>
