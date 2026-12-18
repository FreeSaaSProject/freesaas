<?php
declare(strict_types=1);
/**
 * Storefront slot + booking horizon for /calendar/settings.
 *
 * @var int $intervalMin
 * @var int $lookaheadDays
 * @var string $untilDate
 * @var string $blockedDatesText
 */
$intervalMin = (int)($intervalMin ?? 15);
$lookaheadDays = (int)($lookaheadDays ?? 14);
$untilDate = (string)($untilDate ?? '');
$blockedDatesText = (string)($blockedDatesText ?? '');
$opts = class_exists(BookingSlots::class, false)
    ? BookingSlots::allowedIntervalMinutes()
    : [5, 10, 15, 20, 30];
?>
<input type="hidden" name="sites_slot_settings_save" value="1">
<fieldset class="form-fieldset">
  <legend><?= te('sites.settings.sec.slot_interval') ?></legend>
  <p class="muted"><?= te('sites.settings.slot_interval_hint') ?></p>
  <label><?= te('sites.settings.slot_interval') ?>
    <select name="booking_slot_interval_min">
      <?php foreach ($opts as $m): ?>
        <option value="<?= (int)$m ?>"<?= $intervalMin === (int)$m ? ' selected' : '' ?>>
          <?= te('sites.settings.slot_interval_option', ['n' => (int)$m]) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </label>
</fieldset>

<fieldset class="form-fieldset">
  <legend><?= te('sites.settings.sec.horizon') ?></legend>
  <p class="muted"><?= te('sites.settings.horizon_hint') ?></p>
  <label><?= te('sites.settings.lookahead_days') ?>
    <input type="number" name="booking_lookahead_days" min="1" max="365" step="1"
           value="<?= (int)$lookaheadDays ?>">
    <span class="muted"><?= te('sites.settings.lookahead_days_hint') ?></span>
  </label>
  <label><?= te('sites.settings.until_date') ?>
    <input type="date" name="booking_until_date" value="<?= e($untilDate) ?>">
    <span class="muted"><?= te('sites.settings.until_date_hint') ?></span>
  </label>
  <label><?= te('sites.settings.blocked_dates') ?>
    <textarea name="booking_blocked_dates" rows="4" cols="40"
              placeholder="2026-12-31&#10;2027-01-01"><?= e($blockedDatesText) ?></textarea>
    <span class="muted"><?= te('sites.settings.blocked_dates_hint') ?></span>
  </label>
</fieldset>
