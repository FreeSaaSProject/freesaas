<?php
declare(strict_types=1);
/** @var bool $isNew */
/** @var array<string,mixed> $row */
/** @var string $message */
/** @var string $error */
/** @var string $returnUrl */
/** @var array<int,string> $staffNames */
/** @var list<array{id:int,name:string,price:float,qty:int}> $selectedItems */
/** @var list<array{id:int,name:string,price:float,uses:int}> $frequentGoods */
/** @var string $clientLabel */
/** @var bool $canModify */
/** @var bool $canDelete */
/** @var bool $canMakeProcedures */
/** @var list<array<string,mixed>> $linkedProcedures */
/** @var bool $staffLocked */
/** @var bool $visitsMode */
/** @var bool $canMarkBlock */
/** @var array<int,int> $procedureByGood */
/** @var string $bonusExtraHtml */
/** @var bool $fragment */
/** @var list<array<string,mixed>> $eventActions */
$visitsMode = !empty($visitsMode);
$canMarkBlock = !empty($canMarkBlock);
$canMakeProcedures = !empty($canMakeProcedures);
$procedureByGood = is_array($procedureByGood ?? null) ? $procedureByGood : [];
$selectedItems = is_array($selectedItems ?? null) ? $selectedItems : [];
$frequentGoods = is_array($frequentGoods ?? null) ? $frequentGoods : [];
$fragment = !empty($fragment);
$eventActions = is_array($eventActions ?? null) ? $eventActions : [];

$dtstart = '';
$dtend = '';
if (isset($row['dtstart']) && is_string($row['dtstart']) && strpos($row['dtstart'], 'T') !== false) {
    $dtstart = (string)$row['dtstart'];
} else {
    $dtstart = EventsRepository::tsToLocal((int)($row['dtstart'] ?? 0));
}
if (isset($row['dtend']) && is_string($row['dtend']) && strpos($row['dtend'], 'T') !== false) {
    $dtend = (string)$row['dtend'];
} else {
    $dtend = EventsRepository::tsToLocal((int)($row['dtend'] ?? 0));
}

$readonly = !$canModify;
$isBlock = !empty($row['is_block']) || !$visitsMode;
$realSumm = (float)($row['real_summ'] ?? 0);
$phoneDigits = EventsRepository::normalizeEventPhone((string)($row['phone'] ?? ''));
$dayPart = strlen($dtstart) >= 10 ? substr($dtstart, 0, 10) : '';
$tStart = strlen($dtstart) >= 16 ? substr($dtstart, 11, 5) : '';
$tEnd = strlen($dtend) >= 16 ? substr($dtend, 11, 5) : '';
$heading = $isNew ? t('calendar.event.heading_new') : t('calendar.event.title', ['id' => (int)($row['id'] ?? 0)]);
$formAction = $isNew
    ? '/calendar/events/new'
    : '/calendar/events/' . (int)($row['id'] ?? 0) . '/edit';
?>
<div class="calendar-event-sheet">
  <header class="calendar-event-bar">
    <strong><?= e($heading) ?></strong>
    <?php if (!$isNew && (string)($row['client_confirm'] ?? '') !== ''): ?>
      <?php
        $cc = (string)$row['client_confirm'];
        $ccKey = $cc === 'confirmed' ? 'calendar.event.confirm_yes' : ($cc === 'cancelled' ? 'calendar.event.confirm_no' : '');
        $ccLabel = $ccKey !== '' ? t($ccKey) : $cc;
      ?>
      <span class="muted"><?= te('calendar.event.client_confirm') ?>: <?= e($ccLabel) ?></span>
    <?php endif; ?>
    <span class="calendar-event-bar-actions">
      <?php if ($canModify): ?>
        <button class="btn-primary" type="submit" form="event-edit-form"><?= te('core.common.save') ?></button>
      <?php endif; ?>
      <?php if ($fragment): ?>
        <button type="button" class="btn-secondary" data-event-dialog-close aria-label="<?= te('calendar.event.close') ?>">×</button>
      <?php else: ?>
        <a class="btn-secondary" href="<?= e($returnUrl) ?>"><?= te('core.common.cancel') ?></a>
      <?php endif; ?>
    </span>
  </header>

  <form method="post" action="<?= e($formAction) ?>" class="form-grid calendar-event-main" id="event-edit-form"
        data-calendar-event-form="1"
        data-can-mark-block="<?= $canMarkBlock ? '1' : '0' ?>"
        data-i18n-client-picked="<?= e(t('calendar.event.client_picked')) ?>"
        data-i18n-client-new="<?= e(t('calendar.event.client_walkin')) ?>"
        data-i18n-client-empty="<?= e(t('calendar.event.client_no_match')) ?>"
        data-i18n-remove="<?= e(t('calendar.event.remove_item')) ?>"
        data-i18n-qty="<?= e(t('calendar.event.col_qty')) ?>"
        data-i18n-price="<?= e(t('calendar.event.col_price')) ?>"
        data-i18n-staff-goods="<?= e(t('calendar.event.staff_goods_hint')) ?>"
        data-i18n-duration="<?= e(t('calendar.event.duration_hint')) ?>">
    <input type="hidden" name="ret" value="<?= e($returnUrl) ?>">
    <input type="hidden" name="action" value="save" id="event-form-action">
    <input type="hidden" name="good_id" value="0" id="event-start-good-id">
    <input type="hidden" name="auto_duration" id="event-auto-duration" value="1">

    <?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
    <?php if (!$visitsMode): ?>
      <p class="muted"><?= te('calendar.event.blocks_mode_hint') ?></p>
    <?php endif; ?>

    <fieldset>
      <legend><?= te('calendar.event.sec_time') ?></legend>
      <div class="form-row-inline">
        <label><?= te('calendar.event.col_day') ?>
          <input type="date" id="event-day" value="<?= e($dayPart) ?>" required<?= $readonly ? ' disabled' : '' ?>>
        </label>
        <label><?= te('calendar.event.col_tstart') ?>
          <input type="time" id="event-tstart" value="<?= e($tStart) ?>" required<?= $readonly ? ' disabled' : '' ?>>
        </label>
        <label><?= te('calendar.event.col_tend') ?>
          <input type="time" id="event-tend" value="<?= e($tEnd) ?>" required<?= $readonly ? ' disabled' : '' ?>>
        </label>
        <label><?= te('calendar.event.col_operator') ?>
          <select name="id_operator" id="event-operator" required<?= $readonly || $staffLocked ? ' disabled' : '' ?>>
            <option value="">—</option>
            <?php foreach ($staffNames as $sid => $slabel): ?>
              <option value="<?= (int)$sid ?>"<?= (int)($row['id_operator'] ?? 0) === (int)$sid ? ' selected' : '' ?>><?= e($slabel) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if ($staffLocked): ?>
            <input type="hidden" name="id_operator" id="event-operator-locked" value="<?= (int)($row['id_operator'] ?? 0) ?>">
          <?php endif; ?>
        </label>
        <?php if (class_exists('BranchContext', false) && BranchContext::isActive()): ?>
          <?php $evBranchOpts = BranchContext::pickerOptions(false, (int)($row['id_branch'] ?? 0)); ?>
          <?php if (count($evBranchOpts) > 1 || (int)($row['id_branch'] ?? 0) < 1): ?>
            <label><?= te('branches.field.branch') ?>
              <select name="id_branch"<?= $readonly ? ' disabled' : '' ?>>
                <option value="0"><?= te('branches.picker.auto_or_choose') ?></option>
                <?php foreach ($evBranchOpts as $bid => $blabel): ?>
                  <option value="<?= (int)$bid ?>"<?= (int)($row['id_branch'] ?? 0) === (int)$bid ? ' selected' : '' ?>><?= e($blabel) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
          <?php else: ?>
            <input type="hidden" name="id_branch" value="<?= (int)array_key_first($evBranchOpts) ?>">
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <input type="hidden" name="dtstart" id="event-dtstart" value="<?= e($dtstart) ?>">
      <input type="hidden" name="dtend" id="event-dtend" value="<?= e($dtend) ?>">
      <p class="form-hint" id="event-duration-hint"></p>
      <?php if ($visitsMode && $canMarkBlock): ?>
        <label class="check" id="event-is-block-wrap">
          <input type="checkbox" name="is_block" value="1" id="event-is-block"<?= $isBlock ? ' checked' : '' ?><?= $readonly ? ' disabled' : '' ?>>
          <?= te('calendar.event.col_is_block') ?>
        </label>
      <?php elseif ($visitsMode): ?>
        <input type="hidden" name="is_block" value="0" id="event-is-block-locked">
      <?php else: ?>
        <input type="hidden" name="is_block" value="1">
        <p class="form-hint"><?= te('calendar.event.col_is_block') ?></p>
      <?php endif; ?>
    </fieldset>

    <?php if ($visitsMode): ?>
    <fieldset id="event-client-sec"<?= $isBlock ? ' hidden' : '' ?>>
      <legend><?= te('calendar.event.sec_client') ?></legend>
      <input type="hidden" name="id_user" id="event-client-id" value="<?= (int)($row['id_user'] ?? 0) > 0 ? (int)$row['id_user'] : 0 ?>">
      <div class="form-row-inline">
        <label><?= te('calendar.event.col_phone') ?>
          <input type="tel" name="phone" id="event-phone" class="js-phone-ru"
                 value="<?= e($phoneDigits) ?>"
                 placeholder="+7 (___) ___-__-__"
                 data-phone-invalid="<?= e(t('calendar.event.err.phone_format')) ?>"
                 <?= $readonly ? ' disabled' : '' ?>>
        </label>
        <label><?= te('calendar.event.col_name') ?>
          <input type="text" name="name" id="event-client-name" maxlength="255"
                 value="<?= e((string)($row['name'] ?? '')) ?>"
                 autocomplete="off"
                 placeholder="<?= te('calendar.event.client_search_ph') ?>"
                 <?= $readonly ? ' disabled' : '' ?>>
        </label>
      </div>
      <div id="event-client-suggest" class="calendar-suggest" hidden></div>
      <p id="event-client-status" class="muted calendar-client-status">
        <?php if ((int)($row['id_user'] ?? 0) > 0): ?>
          <?= e(t('calendar.event.client_picked', [
              'name' => $clientLabel !== '' ? $clientLabel : (string)($row['name'] ?? ''),
              'tel' => $phoneDigits,
              'id' => (string)(int)$row['id_user'],
          ])) ?>
          · <a href="/clients/<?= (int)$row['id_user'] ?>"><?= te('calendar.event.open_client') ?></a>
        <?php else: ?>
          <?= te('calendar.event.client_walkin') ?>
        <?php endif; ?>
      </p>
      <details class="calendar-event-note">
        <summary><?= te('calendar.event.col_descr') ?></summary>
        <textarea name="descr" rows="2"<?= $readonly ? ' disabled' : '' ?>><?= e((string)($row['descr'] ?? '')) ?></textarea>
      </details>
    </fieldset>

    <fieldset id="event-content-sec"<?= $isBlock ? ' hidden' : '' ?>>
      <legend><?= te('calendar.event.sec_content') ?></legend>
      <p class="form-hint"><?= te('calendar.event.content_hint_compact') ?></p>
      <p class="form-hint muted" id="event-staff-goods-hint"><?= te('calendar.event.staff_goods_hint') ?></p>

      <?php if (!$readonly): ?>
        <label class="calendar-product-search-label"><?= te('calendar.event.product_search') ?>
          <input type="search" id="event-product-q" autocomplete="off"
                 placeholder="<?= te('calendar.event.product_search_ph') ?>">
        </label>
        <div id="event-product-suggest" class="calendar-suggest" hidden></div>
        <details class="calendar-frequent-wrap" id="event-frequent-wrap"<?= $frequentGoods ? '' : ' hidden' ?>>
          <summary class="btn-secondary btn-sm calendar-frequent-toggle"><?= te('calendar.event.frequent_toggle') ?></summary>
          <div class="calendar-frequent" id="event-frequent">
            <?php foreach ($frequentGoods as $fg): ?>
              <button type="button" class="btn-secondary btn-sm calendar-frequent-btn"
                      data-id="<?= (int)$fg['id'] ?>"
                      data-name="<?= e((string)$fg['name']) ?>"
                      data-price="<?= e((string)(int)round((float)$fg['price'])) ?>"
                      data-time="<?= (int)($fg['time_sec'] ?? 0) ?>">
                <?= e((string)$fg['name']) ?>
              </button>
            <?php endforeach; ?>
          </div>
        </details>
      <?php endif; ?>

      <div id="event-selected-items" class="calendar-selected-items"
           data-readonly="<?= $readonly ? '1' : '0' ?>">
        <?php foreach ($selectedItems as $it):
            $gid = (int)$it['id'];
            $timeSec = 0;
            if (class_exists('ProductsRepository', false)) {
                $p = ProductsRepository::find($gid);
                $timeSec = $p ? max(0, (int)($p['time_sec'] ?? 0)) : 0;
            }
            $procId = (int)($procedureByGood[$gid] ?? 0);
            ?>
          <div class="calendar-selected-row" data-id="<?= $gid ?>" data-time="<?= $timeSec ?>"
               data-qty-locked="<?= $timeSec > 0 ? '1' : '0' ?>"
               data-procedure-id="<?= $procId ?>">
            <input type="hidden" name="content[]" value="<?= $gid ?>">
            <span class="calendar-selected-name">
              <?= e((string)$it['name']) ?>
              <?php if ($procId > 0 && Auth::can('procedures.view')): ?>
                <a class="calendar-selected-proc" href="/procedures/<?= $procId ?>/edit"
                   title="<?= te('calendar.event.item_locked_proc') ?>"><?= te('calendar.event.proc_link', ['id' => $procId]) ?></a>
              <?php elseif ($canMakeProcedures && !$isNew): ?>
                <button type="submit" class="btn-secondary btn-sm calendar-selected-start"
                        name="action" value="create_procedures"
                        data-good-id="<?= $gid ?>"
                        onclick="var h=this.form.querySelector('#event-start-good-id'); if(h){h.value=String(this.getAttribute('data-good-id')||'0');}">
                  <?= te('calendar.event.proc_start') ?>
                </button>
              <?php endif; ?>
            </span>
            <label class="calendar-selected-price"><?= te('calendar.event.col_price') ?>
              <input type="number" min="0" step="1" name="content_price[<?= $gid ?>]"
                     value="<?= e((string)(int)round((float)$it['price'])) ?>"<?= $readonly ? ' disabled' : '' ?>>
            </label>
            <?php if ($timeSec > 0): ?>
              <input type="hidden" name="content_qty[<?= $gid ?>]" value="1">
              <?php if ((int)$it['qty'] > 1): ?>
                <span class="calendar-selected-qty muted" title="<?= te('calendar.event.qty_locked_hint') ?>">×<?= (int)$it['qty'] ?></span>
              <?php endif; ?>
            <?php else: ?>
              <label class="calendar-selected-qty"><?= te('calendar.event.col_qty') ?>
                <input type="number" min="1" step="1" name="content_qty[<?= $gid ?>]"
                       value="<?= (int)$it['qty'] ?>"<?= $readonly ? ' disabled' : '' ?>>
              </label>
            <?php endif; ?>
            <?php if (!$readonly && $procId < 1): ?>
              <button type="button" class="btn-secondary btn-sm calendar-selected-remove" aria-label="<?= te('calendar.event.remove_item') ?>">×</button>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
      <p class="form-hint"><?= te('calendar.event.col_real_summ') ?>: <strong id="event-sum-display"><?= e(number_format($realSumm, 0, '.', ' ')) ?></strong></p>
    </fieldset>
    <?php else: ?>
    <fieldset>
      <legend><?= te('calendar.event.sec_client') ?></legend>
      <label><?= te('calendar.event.col_descr') ?>
        <textarea name="descr" rows="3"<?= $readonly ? ' disabled' : '' ?>><?= e((string)($row['descr'] ?? '')) ?></textarea>
      </label>
    </fieldset>
    <?php endif; ?>

    <?php if (!empty($bonusExtraHtml)): ?>
      <?= $bonusExtraHtml ?>
    <?php endif; ?>
  </form>

  <aside class="calendar-event-rail" aria-label="<?= te('calendar.event.act_rail') ?>">
    <?php foreach ($eventActions as $act):
        if (!is_array($act)) {
            continue;
        }
        $label = (string)($act['label'] ?? '');
        $icon = (string)($act['icon'] ?? '•');
        $reason = trim((string)($act['disabled_reason'] ?? ''));
        $danger = !empty($act['danger']) ? ' is-danger' : '';
        if ($reason !== ''): ?>
      <button type="button" class="calendar-event-act<?= $danger ?>" disabled title="<?= e($reason) ?>"><?= e($icon) ?></button>
        <?php continue; endif;
        $href = trim((string)($act['href'] ?? ''));
        if ($href !== ''): ?>
      <a class="calendar-event-act<?= $danger ?>" href="<?= e($href) ?>" title="<?= e($label) ?>"><?= e($icon) ?></a>
        <?php continue; endif;
        $submit = trim((string)($act['submit_action'] ?? ''));
        if ($submit === '') {
            continue;
        } ?>
      <button type="submit" class="calendar-event-act<?= $danger ?>" form="event-edit-form"
              name="action" value="<?= e($submit) ?>" title="<?= e($label) ?>"
              onclick="var h=document.getElementById('event-start-good-id'); if(h){h.value='0';}"><?= e($icon) ?></button>
    <?php endforeach; ?>
    <?php if (!$isNew): ?>
      <?= EntityDelete::form('calendar_events', (int)($row['id'] ?? 0), [
          'confirm' => 'calendar.event.confirm_delete',
          'label' => '⌫',
          'title' => t('core.common.delete'),
          'class' => 'calendar-event-act-delete',
          'dialog' => $fragment,
          'action_url' => $formAction,
      ]) ?>
    <?php endif; ?>
  </aside>
</div>
