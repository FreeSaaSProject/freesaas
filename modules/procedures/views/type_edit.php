<?php
declare(strict_types=1);
/** @var bool $isNew */
/** @var array<string,mixed> $row */
/** @var string $message */
/** @var string $error */
?>
<section class="page-head">
  <h1><?= $isNew ? te('procedures.type.heading_new') : e((string)($row['type'] ?? '')) ?></h1>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide user-edit-form">
  <label><?= te('procedures.type.col_type') ?>
    <input name="type" maxlength="255" value="<?= e((string)($row['type'] ?? '')) ?>" required>
  </label>
  <label><?= te('procedures.type.col_subtype') ?>
    <input type="number" min="0" name="subtype" value="<?= e((string)($row['subtype'] ?? '0')) ?>">
  </label>
  <label><?= te('procedures.type.col_descr') ?>
    <input name="descr" maxlength="255" value="<?= e((string)($row['descr'] ?? '')) ?>">
  </label>
  <label><?= te('procedures.type.col_bonus') ?>
    <input type="number" step="0.01" name="bonus_procent" value="<?= e((string)($row['bonus_procent'] ?? '0')) ?>">
  </label>
  <label><?= te('procedures.type.col_bonus_out') ?>
    <input type="number" step="0.01" min="0" name="bonus_procent_out" value="<?= e((string)($row['bonus_procent_out'] ?? '0')) ?>">
  </label>
  <label><?= te('procedures.type.col_parallels') ?>
    <input type="number" min="0" name="parallels" value="<?= e((string)($row['parallels'] ?? '0')) ?>">
  </label>
  <label><?= te('procedures.type.col_cons_req') ?>
    <input type="number" min="0" name="cons_req_amo" value="<?= e((string)($row['cons_req_amo'] ?? '0')) ?>">
  </label>
  <label class="check">
    <input type="checkbox" name="multiwork" value="1"<?= !empty($row['multiwork']) ? ' checked' : '' ?>>
    <?= te('procedures.type.multiwork') ?>
  </label>
  <label class="check">
    <input type="checkbox" name="is_medical" value="1"<?= !empty($row['is_medical']) ? ' checked' : '' ?>>
    <?= te('procedures.type.is_medical') ?>
  </label>
  <label class="check">
    <input type="checkbox" name="site_amo_show" value="1"<?= !empty($row['site_amo_show']) ? ' checked' : '' ?>>
    <?= te('procedures.type.site_amo_show') ?>
  </label>

  <?php if (ProcedureTypesRepository::showCogsModeField()): ?>
    <?php $cogsMode = ProcedureTypesRepository::normalizeCogsMode($row['cogs_mode'] ?? ProcedureTypesRepository::COGS_NORMS); ?>
    <label><?= te('procedures.type.cogs_mode') ?>
      <select name="cogs_mode">
        <option value="<?= (int)ProcedureTypesRepository::COGS_NORMS ?>"<?= $cogsMode === ProcedureTypesRepository::COGS_NORMS ? ' selected' : '' ?>><?= te('procedures.type.cogs_mode.norms') ?></option>
        <option value="<?= (int)ProcedureTypesRepository::COGS_ACTUAL ?>"<?= $cogsMode === ProcedureTypesRepository::COGS_ACTUAL ? ' selected' : '' ?>><?= te('procedures.type.cogs_mode.actual') ?></option>
        <option value="<?= (int)ProcedureTypesRepository::COGS_DPS ?>"<?= $cogsMode === ProcedureTypesRepository::COGS_DPS ? ' selected' : '' ?>><?= te('procedures.type.cogs_mode.dps') ?></option>
      </select>
    </label>
    <p class="muted"><?= te('procedures.type.cogs_mode.hint') ?></p>
  <?php endif; ?>

  <?php
  $typeSections = EventBus::emit('procedures.type_edit.sections', [
      'id' => (int)($row['id'] ?? 0),
      'is_new' => !empty($isNew),
      'row' => $row,
      'html' => '',
  ]);
  if (!empty($typeSections['html'])) {
      echo $typeSections['html'];
  }
  ?>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/procedure-types"><?= te('core.common.cancel') ?></a>
  </div>
</form>

<?php if (empty($isNew) && empty($is_new)): ?>
<?= EntityDelete::form('procedure_types', (int)($row['id'] ?? 0)) ?>
<?php endif; ?>

