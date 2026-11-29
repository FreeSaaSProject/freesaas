<?php
declare(strict_types=1);
/** @var bool $isNew */
/** @var array<string,mixed> $row */
/** @var array<string,mixed>|null $type */
/** @var array<int,array<string,mixed>> $typeMeta */
/** @var array{defaults:array,buttons:array} $prevSuggestions */
/** @var array<string,bool> $prevApplied */
/** @var list<array{id:int,name:string,cnt:int,total:int}> $supplierSuggestions */
/** @var array<int,string> $accounts */
/** @var array<int,string> $staff */
/** @var array<int,string> $suppliers */
/** @var array<int,string> $actOptions */
/** @var string $dtValue */
/** @var string $dtPromisedValue */
/** @var string $message */
/** @var string $error */
/** @var bool $stickersEnabled */
/** @var string $extraFieldsHtml */
/** @var string $extraSectionsHtml */
/** @var bool $canConvertToTransfer */
/** @var array<int,string> $transferTypes */
$hasType = $type !== null;
$canConvertToTransfer = !empty($canConvertToTransfer);
$transferTypes = is_array($transferTypes ?? null) ? $transferTypes : [];
$fromAccountId = (int)($row['account_id'] ?? 0);
$dtPromisedValue = (string)($dtPromisedValue ?? '');
$hasPromise = $dtPromisedValue !== '';
$showPromiseExecuted = $hasPromise && strtotime($dtPromisedValue . ' 00:00:00') !== false
    && strtotime($dtPromisedValue . ' 00:00:00') <= time();
$types = [];
foreach ($typeMeta as $tid => $meta) {
    $types[(int)$tid] = (string)$meta['name'];
}
$typeMetaJson = json_encode($typeMeta, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
if ($typeMetaJson === false) {
    $typeMetaJson = '{}';
}
$prevButtons = is_array($prevSuggestions['buttons'] ?? null) ? $prevSuggestions['buttons'] : [];
$supplierSuggestions = is_array($supplierSuggestions ?? null) ? $supplierSuggestions : [];
$dirRaw = $row['direction'] ?? '';
$dirSelected = ($dirRaw === '' || $dirRaw === null) ? null : (int)$dirRaw;
$showAct = $hasType && $stickersEnabled && !empty($type['act_in_enabled']);
$supplierRequired = $hasType && !empty($type['supplier_enabled']);
$convertOpen = $canConvertToTransfer
    && $error !== ''
    && (string)($_POST['action'] ?? '') === 'convert_to_transfer';
$postedTransferTypeId = $convertOpen ? (int)($_POST['transfer_type_id'] ?? 0) : 0;
$postedTransferAccountTo = $convertOpen ? (int)($_POST['transfer_account_to'] ?? 0) : 0;
?>
<section class="page-head"><h1><?= $isNew ? te('ledger.moves.edit_new') : e('#' . (int)($row['id'] ?? 0)) ?><?= $moveBadgeHtml ?? '' ?></h1></section>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e_nl($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e_nl($error) ?></div><?php endif; ?>
<form method="post" class="form-grid form-wide ledger-move-form" data-ledger-move-form="1"<?= $isNew ? ' data-ledger-move-new="1"' : '' ?>>
  <script type="application/json" id="ledger-type-meta"><?= $typeMetaJson ?></script>
  <label><?= te('ledger.moves.col.type') ?>
    <select name="type_id" id="ledger-move-type" required data-ledger-type-select<?= $isNew ? ' data-ledger-type-reload="1"' : '' ?>>
      <option value=""><?= te('ledger.moves.type_pick') ?></option>
      <?php foreach ($types as $tid => $tname): ?>
        <option value="<?= (int)$tid ?>"<?= (int)($row['type_id'] ?? 0) === (int)$tid ? ' selected' : '' ?>><?= e($tname) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('ledger.moves.col.dt') ?><input type="datetime-local" name="dt" value="<?= e($dtValue) ?>" required></label>
  <label class="ledger-move-descr"><?= te('ledger.moves.col.descr') ?>
    <input type="text" name="descr" value="<?= e((string)($row['descr'] ?? '')) ?>" autocomplete="on">
  </label>

  <label data-ledger-field="account"<?= $hasType ? '' : ' hidden' ?>><?= te('ledger.moves.col.account') ?><?php if (!empty($prevApplied['account_id'])): ?> <span class="muted"><?= te('ledger.moves.prev_mark') ?></span><?php endif; ?>
    <select name="account_id" id="ledger-move-account">
      <option value=""><?= te('ledger.moves.filter_all') ?></option>
      <?php foreach ($accounts as $aid => $aname): ?>
        <option value="<?= (int)$aid ?>"<?= (int)($row['account_id'] ?? 0) === (int)$aid ? ' selected' : '' ?>><?= e($aname) ?></option>
      <?php endforeach; ?>
    </select>
    <?php if ($isNew && !empty($prevButtons['account_id'])): ?>
      <span class="ledger-prev-btns">
        <?php foreach ($prevButtons['account_id'] as $btn): ?>
          <button type="button" class="btn-secondary" data-ledger-prev-fill="account_id" data-val="<?= e((string)$btn['val']) ?>">
            → <?= e((string)$btn['label']) ?><?php if ((int)$btn['total'] > 1): ?> (<?= (int)$btn['cnt'] ?>/<?= (int)$btn['total'] ?>)<?php endif; ?>
          </button>
        <?php endforeach; ?>
      </span>
    <?php endif; ?>
  </label>

  <label data-ledger-field="payment"<?= ($hasType && !empty($type['payment_enabled'])) ? '' : ' hidden' ?>><?= te('ledger.moves.field.payment') ?>
    <input type="text" name="payment_id" inputmode="numeric" pattern="[0-9]*" autocomplete="off"
           value="<?= e((string)((int)($row['payment_id'] ?? 0))) ?>">
  </label>
  <label data-ledger-field="user_payment"<?= ($hasType && !empty($type['user_payment_enabled'])) ? '' : ' hidden' ?>><?= te('ledger.moves.field.user_payment') ?>
    <select name="user_payment">
      <option value="0">—</option>
      <?php foreach ($staff as $sid => $sname): ?>
        <option value="<?= (int)$sid ?>"<?= (int)($row['user_payment'] ?? 0) === (int)$sid ? ' selected' : '' ?>><?= e($sname) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label data-ledger-field="supplier"<?= $supplierRequired ? '' : ' hidden' ?>><?= te('ledger.moves.field.supplier') ?><?php if (!empty($prevApplied['supplier_id'])): ?> <span class="muted"><?= te('ledger.moves.prev_mark') ?></span><?php endif; ?>
    <select name="supplier_id" id="ledger-move-supplier"<?= $supplierRequired ? ' required' : '' ?> data-ledger-supplier-select>
      <option value=""><?= te('ledger.moves.supplier_pick') ?></option>
      <?php foreach ($suppliers as $sid => $sname): ?>
        <option value="<?= (int)$sid ?>"<?= (int)($row['supplier_id'] ?? 0) === (int)$sid ? ' selected' : '' ?>><?= e($sname) ?></option>
      <?php endforeach; ?>
    </select>
    <?php if ($supplierSuggestions !== []): ?>
      <span class="ledger-prev-btns ledger-supplier-fingerprint" title="<?= te('ledger.moves.supplier_suggest_hint') ?>">
        <?php foreach ($supplierSuggestions as $sug): ?>
          <button type="button" class="btn-secondary" data-ledger-prev-fill="supplier_id" data-val="<?= (int)$sug['id'] ?>">
            → <?= e((string)$sug['name']) ?><?php if ((int)$sug['total'] > 1): ?> (<?= (int)$sug['cnt'] ?>/<?= (int)$sug['total'] ?>)<?php endif; ?>
          </button>
        <?php endforeach; ?>
      </span>
    <?php elseif ($isNew && !empty($prevButtons['supplier_id'])): ?>
      <span class="ledger-prev-btns">
        <?php foreach ($prevButtons['supplier_id'] as $btn): ?>
          <?php if ((int)$btn['val'] < 1) { continue; } ?>
          <button type="button" class="btn-secondary" data-ledger-prev-fill="supplier_id" data-val="<?= e((string)$btn['val']) ?>">
            → <?= e((string)$btn['label']) ?><?php if ((int)$btn['total'] > 1): ?> (<?= (int)$btn['cnt'] ?>/<?= (int)$btn['total'] ?>)<?php endif; ?>
          </button>
        <?php endforeach; ?>
      </span>
    <?php endif; ?>
  </label>

  <?php if ($stickersEnabled): ?>
  <label data-ledger-field="act"<?= $showAct ? '' : ' hidden' ?>><?= te('ledger.moves.field.act2_in') ?>
    <select name="act2_in">
      <option value="0">—</option>
      <?php foreach ($actOptions as $aid => $alabel): ?>
        <option value="<?= (int)$aid ?>"<?= (int)($row['act2_in'] ?? 0) === (int)$aid ? ' selected' : '' ?>><?= e($alabel) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label class="check" data-ledger-field="act_not_req"<?= $showAct ? '' : ' hidden' ?>>
    <input type="checkbox" name="act2_not_req" value="1"<?= !empty($row['act2_not_req']) ? ' checked' : '' ?>>
    <?= te('ledger.moves.field.act2_not_req') ?>
  </label>
  <?php endif; ?>

  <?= $extraFieldsHtml ?? '' ?>
  <label class="check" data-ledger-field="unconfirmed"<?= $hasType ? '' : ' hidden' ?>>
    <input type="checkbox" name="unconfirmed" value="1"<?= !empty($row['unconfirmed']) ? ' checked' : '' ?>> <?= te('ledger.moves.field.unconfirmed') ?>
  </label>

  <details data-ledger-field="promised" class="ledger-promised-field"<?= $hasType ? '' : ' hidden' ?><?= $hasPromise ? ' open' : '' ?>>
    <summary>
      <span data-ledger-promised-label><?= te('ledger.moves.promised.legend') ?></span><?php if ($hasPromise): ?>
      <span class="muted" data-ledger-promised-date-label><?= e($dtPromisedValue) ?></span><?php endif; ?>
    </summary>
    <p class="muted"><?= te('ledger.moves.promised.hint') ?></p>
    <label><?= te('ledger.moves.field.dt_promised') ?>
      <input type="date" name="dt_promised" id="ledger-dt-promised" value="<?= e($dtPromisedValue) ?>" data-ledger-promised-date>
    </label>
    <label class="check" data-ledger-promised-executed<?= $showPromiseExecuted ? '' : ' hidden' ?>>
      <input type="checkbox" name="promise_executed" value="1"<?= !empty($row['promise_executed']) ? ' checked' : '' ?>>
      <?= te('ledger.moves.field.promise_executed') ?>
    </label>
    <?php /* Not .page-actions — that class is sticky and would cover Save while open. */ ?>
    <div class="ledger-promised-actions">
      <button type="button" class="btn-secondary" data-ledger-promised-clear><?= te('ledger.moves.promised.clear') ?></button>
    </div>
  </details>

  <div class="ledger-dir-sum-row">
    <div data-ledger-field="direction" class="ledger-dir-switch-wrap"<?= $hasType ? '' : ' hidden' ?>>
      <?php if (!empty($prevApplied['direction'])): ?>
        <span class="muted ledger-dir-prev-mark"><?= te('ledger.moves.prev_mark') ?></span>
      <?php endif; ?>
      <div class="ledger-dir-switch" role="radiogroup" aria-label="<?= te('ledger.moves.col.direction') ?>">
        <label class="ledger-dir-chip ledger-dir-in<?= $dirSelected === 1 ? ' is-selected' : '' ?>">
          <input type="radio" name="direction" value="1"<?= $hasType ? ' required' : '' ?><?= $dirSelected === 1 ? ' checked' : '' ?>>
          <span class="ledger-dir-sign" aria-hidden="true">+</span>
          <span class="ledger-dir-label"><?= te('ledger.dir.label.in') ?></span>
        </label>
        <label class="ledger-dir-chip ledger-dir-out<?= $dirSelected === -1 ? ' is-selected' : '' ?>">
          <input type="radio" name="direction" value="-1"<?= $hasType ? ' required' : '' ?><?= $dirSelected === -1 ? ' checked' : '' ?>>
          <span class="ledger-dir-sign" aria-hidden="true">−</span>
          <span class="ledger-dir-label"><?= te('ledger.dir.label.out') ?></span>
        </label>
      </div>
      <?php if ($isNew && !empty($prevButtons['direction'])): ?>
        <div class="ledger-prev-btns">
          <?php foreach ($prevButtons['direction'] as $btn): ?>
            <button type="button" class="btn-secondary" data-ledger-prev-fill="direction" data-val="<?= e((string)$btn['val']) ?>">
              → <?= e((string)$btn['label']) ?><?php if ((int)$btn['total'] > 1): ?> (<?= (int)$btn['cnt'] ?>/<?= (int)$btn['total'] ?>)<?php endif; ?>
            </button>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <label class="ledger-sum-field"><?= te('ledger.moves.col.sum') ?>
      <input type="text" name="summ" inputmode="decimal" data-money-input autocomplete="off"
             value="<?= e((string)($row['summ'] ?? '')) ?>" required>
    </label>
  </div>

  <div class="ledger-move-preview" data-ledger-preview data-url="/ledger/moves/preview" data-move-id="<?= $isNew ? 0 : (int)($row['id'] ?? 0) ?>" aria-live="polite" hidden></div>

  <div class="page-actions">
    <button class="btn-primary" type="submit" name="action" value="save" data-ledger-save<?= $hasType ? '' : ' hidden' ?>><?= te('core.common.save') ?></button>
    <p class="muted" data-ledger-type-hint<?= $hasType ? ' hidden' : '' ?>><?= te('ledger.moves.type_pick_hint') ?></p>
    <a class="btn-secondary" href="/ledger/moves"><?= te('core.common.cancel') ?></a>
    <?php if ($canConvertToTransfer): ?>
      <button type="button" class="btn-secondary" data-ledger-convert-open<?= $convertOpen ? ' hidden' : '' ?>>
        <?= te('ledger.moves.convert_title') ?>
      </button>
    <?php endif; ?>
  </div>
</form>
<?php if (!empty($extraSectionsHtml)): ?>
  <?= $extraSectionsHtml ?>
<?php endif; ?>
<?php if ($canConvertToTransfer): ?>
<section class="ledger-convert-transfer" data-ledger-convert-panel<?= $convertOpen ? '' : ' hidden' ?>>
  <h2><?= te('ledger.moves.convert_title') ?></h2>
  <p class="muted"><?= te('ledger.moves.convert_hint') ?></p>
  <form method="post" class="form-grid form-wide" onsubmit="return confirm(<?= tj('ledger.moves.convert_confirm') ?>);">
    <input type="hidden" name="action" value="convert_to_transfer">
    <label><?= te('ledger.moves.col.type') ?>
      <select name="transfer_type_id" required>
        <option value=""><?= te('ledger.moves.type_pick') ?></option>
        <?php foreach ($transferTypes as $tid => $tname): ?>
          <option value="<?= (int)$tid ?>"<?= $postedTransferTypeId === (int)$tid ? ' selected' : '' ?>><?= e($tname) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('ledger.moves.field.account_to') ?>
      <select name="transfer_account_to" required>
        <option value=""><?= te('ledger.moves.filter_all') ?></option>
        <?php foreach ($accounts as $aid => $aname): ?>
          <?php if ((int)$aid === $fromAccountId) {
              continue;
          } ?>
          <option value="<?= (int)$aid ?>"<?= $postedTransferAccountTo === (int)$aid ? ' selected' : '' ?>><?= e($aname) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <div class="page-actions">
      <button type="submit" class="btn-secondary"><?= te('ledger.moves.convert_submit') ?></button>
    </div>
  </form>
</section>
<?php endif; ?>
<?php if (!$isNew): ?>
<?= EntityDelete::form('ledger_moves', (int)($row['id'] ?? 0), [
    'confirm' => 'ledger.moves.confirm_delete',
]) ?>
<?php endif; ?>
