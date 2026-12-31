<?php
declare(strict_types=1);
/** @var bool $isNew */
/** @var array<string,mixed> $row */
/** @var array<int,string> $parentOptions */
/** @var array<int,string> $accounts */
/** @var array<int,string> $procedureTypes */
/** @var string $message */
/** @var string $error */
$procedureTypes = isset($procedureTypes) && is_array($procedureTypes) ? $procedureTypes : [];
?>
<section class="page-head"><h1><?= $isNew ? te('ledger.types.edit_new') : e((string)($row['name'] ?? '')) ?></h1></section>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<form method="post" class="form-grid form-wide">
  <label><?= te('ledger.types.col.name') ?><input name="name" value="<?= e((string)($row['name'] ?? '')) ?>" required></label>
  <label><?= te('ledger.accounts.col.descr') ?><input name="descr" value="<?= e((string)($row['descr'] ?? '')) ?>"></label>
  <label><?= te('ledger.types.col.parent') ?>
    <select name="pid">
      <?php foreach ($parentOptions as $pid => $pname): ?>
        <option value="<?= (int)$pid ?>"<?= (int)($row['pid'] ?? 0) === (int)$pid ? ' selected' : '' ?>><?= e($pname) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('ledger.types.col.account') ?>
    <select name="account_id">
      <option value="0">—</option>
      <?php foreach ($accounts as $aid => $aname): ?>
        <option value="<?= (int)$aid ?>"<?= (int)($row['account_id'] ?? 0) === (int)$aid ? ' selected' : '' ?>><?= e($aname) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('ledger.types.col.direction') ?>
    <select name="direction">
      <?php foreach ([1, -1, 0] as $d): ?>
        <option value="<?= $d ?>"<?= (int)($row['direction'] ?? 0) === $d ? ' selected' : '' ?>><?= e(LedgerMovesRepository::directionLabel($d)) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('ledger.types.col.odds') ?>
    <select name="odds_type">
      <?php foreach ([1, 2, 3] as $o): ?>
        <option value="<?= $o ?>"<?= (int)($row['odds_type'] ?? 0) === $o ? ' selected' : '' ?>><?= e(AccountMoveTypesRepository::oddsLabel($o)) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>NUM<input type="number" name="num" value="<?= e((string)((int)($row['num'] ?? 0))) ?>"></label>
  <label class="check"><input type="checkbox" name="enabled" value="1"<?= !empty($row['enabled']) ? ' checked' : '' ?>> <?= te('ledger.types.col.enabled') ?></label>
  <label class="check"><input type="checkbox" name="payment_enabled" value="1"<?= !empty($row['payment_enabled']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.payment') ?></label>
  <label><?= te('ledger.types.fot_kind') ?>
    <select name="fot_kind">
      <?php foreach ([0, 1, 2] as $fk): ?>
        <option value="<?= $fk ?>"<?= (int)($row['fot_kind'] ?? 0) === $fk ? ' selected' : '' ?>><?= e(AccountMoveTypesRepository::fotKindLabel($fk)) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <p class="muted"><?= te('ledger.types.fot_kind_hint') ?></p>
  <label class="check"><input type="checkbox" name="is_payroll_burden" value="1"<?= !empty($row['is_payroll_burden']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.is_payroll_burden') ?></label>
  <p class="muted"><?= te('ledger.types.flag.is_payroll_burden_hint') ?></p>
  <?php if ($procedureTypes !== [] && LedgerSettings::directionsEnabled()): ?>
  <label><?= te('ledger.types.field.procedure_type') ?>
    <select name="procedure_type_id">
      <option value="0"><?= te('ledger.moves.direction_none') ?></option>
      <?php foreach ($procedureTypes as $ptid => $ptname): ?>
        <option value="<?= (int)$ptid ?>"<?= (int)($row['procedure_type_id'] ?? 0) === (int)$ptid ? ' selected' : '' ?>><?= e($ptname) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <p class="muted"><?= te('ledger.types.field.procedure_type_hint') ?></p>
  <?php if (empty($isNew)): ?>
  <label class="check"><input type="checkbox" name="apply_procedure_type_to_moves" value="1" checked> <?= te('ledger.types.field.apply_procedure_type_to_moves') ?></label>
  <?php endif; ?>
  <?php else: ?>
  <input type="hidden" name="procedure_type_id" value="<?= (int)($row['procedure_type_id'] ?? 0) ?>">
  <?php endif; ?>
  <label class="check"><input type="checkbox" name="user_payment_enabled" value="1"<?= !empty($row['user_payment_enabled']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.user_payment') ?></label>
  <?php if (ModuleManager::isEnabled('suppliers') || !empty($row['supplier_enabled'])): ?>
  <label class="check"><input type="checkbox" name="supplier_enabled" value="1"<?= !empty($row['supplier_enabled']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.supplier') ?></label>
  <?php else: ?>
  <input type="hidden" name="supplier_enabled" value="0">
  <?php endif; ?>
  <?php if (ModuleManager::isEnabled('stickers') || !empty($row['act_in_enabled'])): ?>
  <label class="check"><input type="checkbox" name="act_in_enabled" value="1"<?= !empty($row['act_in_enabled']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.act_in') ?></label>
  <?php else: ?>
  <input type="hidden" name="act_in_enabled" value="0">
  <?php endif; ?>
  <label class="check"><input type="checkbox" name="linked_enabled" value="1"<?= !empty($row['linked_enabled']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.linked') ?></label>
  <?php if (ModuleManager::isEnabled('funds') || !empty($row['fund_enabled'])): ?>
  <label class="check"><input type="checkbox" name="fund_enabled" value="1"<?= !empty($row['fund_enabled']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.fund') ?></label>
  <?php else: ?>
  <input type="hidden" name="fund_enabled" value="0">
  <?php endif; ?>
  <label class="check"><input type="checkbox" name="exclude_pl" value="1"<?= !empty($row['exclude_pl']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.exclude_pl') ?></label>
  <label class="check"><input type="checkbox" name="is_div" value="1"<?= !empty($row['is_div']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.is_div') ?></label>
  <label class="check"><input type="checkbox" name="is_equity_cap" value="1"<?= !empty($row['is_equity_cap']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.is_equity_cap') ?></label>
  <label class="check"><input type="checkbox" name="is_asset_sale" value="1"<?= !empty($row['is_asset_sale']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.is_asset_sale') ?></label>
  <label class="check"><input type="checkbox" name="usno_paying" value="1"<?= !empty($row['usno_paying']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.usno_paying') ?></label>
  <label class="check"><input type="checkbox" name="usno_discounting" value="1"<?= !empty($row['usno_discounting']) ? ' checked' : '' ?>> <?= te('ledger.types.flag.usno_discounting') ?></label>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/account-move-types"><?= te('core.common.cancel') ?></a>
  </div>
</form>

<?php if (empty($isNew) && empty($is_new)): ?>
<?= EntityDelete::form('ledger_types', (int)($row['id'] ?? 0)) ?>
<?php endif; ?>

