<?php
declare(strict_types=1);
/**
 * Slot interval fieldset for /calendar/settings (legacy API channels).
 *
 * @var int $intervalApi
 * @var int $intervalTermy
 * @var int $termyLookaheadDays
 * @var string $termyUntilDate
 * @var string $termyBlockedDatesText
 */
$intervalApi = (int)($intervalApi ?? 15);
$intervalTermy = (int)($intervalTermy ?? 15);
$termyLookaheadDays = (int)($termyLookaheadDays ?? 0);
$termyUntilDate = (string)($termyUntilDate ?? '');
$termyBlockedDatesText = (string)($termyBlockedDatesText ?? '');
$opts = class_exists(BookingSlots::class, false)
    ? BookingSlots::allowedIntervalMinutes()
    : [5, 10, 15, 20, 30];
?>
<input type="hidden" name="likespa_slot_settings_save" value="1">
<fieldset class="form-fieldset">
  <legend><?= te('likespa.settings.sec.slot_intervals') ?></legend>
  <p class="muted"><?= te('likespa.settings.slot_intervals_hint') ?></p>
  <label><?= te('likespa.settings.slot_interval_api') ?>
    <select name="slot_interval_min_api">
      <?php foreach ($opts as $m): ?>
        <option value="<?= (int)$m ?>"<?= $intervalApi === (int)$m ? ' selected' : '' ?>>
          <?= te('likespa.settings.slot_interval_option', ['n' => (int)$m]) ?>
        </option>
      <?php endforeach; ?>
    </select>
    <span class="muted"><?= te('likespa.settings.slot_interval_api_hint') ?></span>
  </label>
  <label><?= te('likespa.settings.slot_interval_termy') ?>
    <select name="slot_interval_min_termy">
      <?php foreach ($opts as $m): ?>
        <option value="<?= (int)$m ?>"<?= $intervalTermy === (int)$m ? ' selected' : '' ?>>
          <?= te('likespa.settings.slot_interval_option', ['n' => (int)$m]) ?>
        </option>
      <?php endforeach; ?>
    </select>
    <span class="muted"><?= te('likespa.settings.slot_interval_termy_hint') ?></span>
  </label>
</fieldset>

<fieldset class="form-fieldset">
  <legend><?= te('likespa.settings.sec.termy_horizon') ?></legend>
  <p class="muted"><?= te('likespa.settings.termy_horizon_hint') ?></p>
  <label><?= te('likespa.settings.termy_lookahead_days') ?>
    <input type="number" name="termy_lookahead_days" min="0" max="365" step="1"
           value="<?= (int)$termyLookaheadDays ?>">
    <span class="muted"><?= te('likespa.settings.termy_lookahead_days_hint') ?></span>
  </label>
  <label><?= te('likespa.settings.termy_until_date') ?>
    <input type="date" name="termy_until_date" value="<?= e($termyUntilDate) ?>">
    <span class="muted"><?= te('likespa.settings.termy_until_date_hint') ?></span>
  </label>
  <label><?= te('likespa.settings.termy_blocked_dates') ?>
    <textarea name="termy_blocked_dates" rows="4" cols="40"
              placeholder="2026-12-31&#10;2027-01-01"><?= e($termyBlockedDatesText) ?></textarea>
    <span class="muted"><?= te('likespa.settings.termy_blocked_dates_hint') ?></span>
  </label>
</fieldset>
