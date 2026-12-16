<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var list<array<string,mixed>> $meetings */
/** @var array<int,string> $staff */
/** @var int $userId */
/** @var bool $canEdit */
/** @var string $dateFrom */
/** @var string $dateTo */
/** @var string $defStart */
/** @var string $defEnd */
$statusLabel = static function (string $s): string {
    return $s === '' ? '—' : t('calendar.meetings.status.' . $s);
};
?>
<section class="page-head">
  <p class="lede"><?= t('calendar.meetings.lede') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form class="filters" method="get" action="/calendar/meetings">
  <label><?= te('calendar.meetings.from') ?>
    <input type="date" name="date_from" value="<?= e($dateFrom) ?>">
  </label>
  <label><?= te('calendar.meetings.to') ?>
    <input type="date" name="date_to" value="<?= e($dateTo) ?>">
  </label>
  <button class="btn-secondary" type="submit"><?= te('calendar.meetings.show') ?></button>
</form>

<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('calendar.meetings.col.when') ?></th>
        <th><?= te('calendar.meetings.col.title') ?></th>
        <th><?= te('calendar.meetings.col.organizer') ?></th>
        <th><?= te('calendar.meetings.col.attendees') ?></th>
        <th><?= te('calendar.meetings.col.my_status') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($meetings as $m): ?>
      <?php $isOrganizer = (int)$m['organizer_id'] === $userId; ?>
      <tr>
        <td><?= e(I18n::formatDate((int)$m['dtstart'], 'datetime')) ?> – <?= e(date('H:i', (int)$m['dtend'])) ?></td>
        <td>
          <strong><?= (string)$m['title'] !== '' ? e((string)$m['title']) : te('calendar.meetings.untitled') ?></strong>
          <?php if ((string)$m['descr'] !== ''): ?><div class="muted"><?= e((string)$m['descr']) ?></div><?php endif; ?>
        </td>
        <td><?= e($staff[(int)$m['organizer_id']] ?? ('#' . (int)$m['organizer_id'])) ?></td>
        <td>
          <?php foreach ($m['attendees'] as $a): ?>
            <div><?= e($staff[(int)$a['user_id']] ?? ('#' . (int)$a['user_id'])) ?>
              <span class="muted">· <?= e($statusLabel((string)$a['status'])) ?></span></div>
          <?php endforeach; ?>
        </td>
        <td><?= e($statusLabel((string)$m['my_status'])) ?></td>
        <td>
          <?php if (!$isOrganizer && (string)$m['my_status'] !== ''): ?>
            <form method="post" class="inline-form">
              <input type="hidden" name="action" value="respond">
              <input type="hidden" name="event_id" value="<?= (int)$m['id'] ?>">
              <button class="btn-sm" type="submit" name="status" value="accepted"><?= te('calendar.meetings.accept') ?></button>
              <button class="btn-sm" type="submit" name="status" value="declined"><?= te('calendar.meetings.decline') ?></button>
            </form>
          <?php endif; ?>
          <?php if ($isOrganizer && $canEdit): ?>
            <form method="post" class="inline-form">
              <input type="hidden" name="action" value="cancel">
              <input type="hidden" name="event_id" value="<?= (int)$m['id'] ?>">
              <button class="btn-sm" type="submit"><?= te('calendar.meetings.cancel') ?></button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$meetings): ?>
      <tr><td colspan="6" class="muted"><?= te('calendar.meetings.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>

<?php if ($canEdit): ?>
<section class="page-head">
  <h2><?= te('calendar.meetings.new') ?></h2>
</section>
<form method="post" class="form-grid">
  <input type="hidden" name="action" value="create">
  <label><?= te('calendar.meetings.field.title') ?>
    <input name="title" maxlength="255" placeholder="<?= te('calendar.meetings.field.title_hint') ?>">
  </label>
  <label><?= te('calendar.meetings.field.start') ?>
    <input type="datetime-local" name="dtstart" required value="<?= e($defStart) ?>">
  </label>
  <label><?= te('calendar.meetings.field.end') ?>
    <input type="datetime-local" name="dtend" required value="<?= e($defEnd) ?>">
  </label>
  <label><?= te('calendar.meetings.field.attendees') ?>
    <select name="attendees[]" multiple size="8" required>
      <?php foreach ($staff as $uid => $uname): ?>
        <?php if ((int)$uid === $userId) { continue; } ?>
        <option value="<?= (int)$uid ?>"><?= e((string)$uname) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('calendar.meetings.field.descr') ?>
    <textarea name="descr" rows="3"></textarea>
  </label>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('calendar.meetings.create') ?></button>
  </div>
</form>
<?php endif; ?>
