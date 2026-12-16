<?php
declare(strict_types=1);
/** @var bool $qrArchive */
/** @var bool $qrLib */
/** @var bool $fillTemplates */
/** @var array<string,string> $org */
/** @var string $message */
/** @var string $error */
/** @var string $dadataKey */
$error = $error ?? '';
$dadataKey = $dadataKey ?? '';

$secSupplier = [
    'name', 'short_name', 'brand', 'inn', 'kpp', 'ogrn', 'ogrn_date', 'okpo', 'registrar',
    'address', 'city', 'region', 'region_genitive', 'phone', 'email', 'site', 'domain',
];
$secLicense = [
    'license', 'license_date', 'license_issuer', 'license_issuer_address', 'license_scope',
];
$secBank = ['bank', 'bank_invoice', 'bik', 'account', 'corr_account'];
$secSignatory = [
    'director', 'director_genitive', 'director_short', 'director_short_genitive',
    'director_title', 'director_title_genitive', 'director_initials', 'accountant_initials', 'authority',
];
$long = ['license_scope', 'license_issuer_address', 'address', 'registrar', 'authority'];

$field = static function (string $k, array $org, array $long) : void {
    ?>
    <label><?= te('docs.org.' . $k) ?> <code class="muted">{org.<?= e($k) ?>}</code>
      <?php if (in_array($k, $long, true)): ?>
        <textarea name="org[<?= e($k) ?>]" rows="<?= $k === 'license_scope' ? 4 : 2 ?>"><?= e($org[$k] ?? '') ?></textarea>
      <?php else: ?>
        <input name="org[<?= e($k) ?>]" value="<?= e($org[$k] ?? '') ?>" maxlength="500"
               placeholder="<?= te('docs.sample.org.' . $k) ?>"<?= $k === 'inn' ? ' data-docs-inn' : '' ?>>
      <?php endif; ?>
    </label>
    <?php
};
?>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" enctype="multipart/form-data" class="form-grid form-wide" data-docs-settings>
  <fieldset>
    <legend><?= te('docs.settings.sec_org') ?></legend>
    <p class="form-hint"><?= te('docs.settings.org_hint') ?></p>
    <div class="docs-inn-row" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap;margin-bottom:.75rem">
      <label style="flex:1;min-width:12rem;margin:0"><?= te('docs.org.inn') ?>
        <input name="org[inn]" value="<?= e($org['inn'] ?? '') ?>" maxlength="12" data-docs-inn
               placeholder="<?= te('docs.sample.org.inn') ?>">
      </label>
      <button type="button" class="btn-secondary" data-docs-inn-lookup><?= te('docs.settings.inn.lookup') ?></button>
      <span class="muted" data-docs-inn-status style="min-width:8rem"></span>
    </div>
    <?php foreach ($secSupplier as $k): ?>
      <?php if ($k === 'inn') { continue; } ?>
      <?php $field($k, $org, $long); ?>
    <?php endforeach; ?>
  </fieldset>

  <fieldset>
    <legend><?= te('docs.settings.sec_license') ?></legend>
    <?php foreach ($secLicense as $k): ?>
      <?php $field($k, $org, $long); ?>
    <?php endforeach; ?>
  </fieldset>

  <fieldset>
    <legend><?= te('docs.settings.sec_bank') ?></legend>
    <p class="form-hint"><?= te('docs.settings.bank_hint') ?></p>
    <?php foreach ($secBank as $k): ?>
      <?php $field($k, $org, $long); ?>
    <?php endforeach; ?>
  </fieldset>

  <fieldset>
    <legend><?= te('docs.settings.sec_signatory') ?></legend>
    <?php foreach ($secSignatory as $k): ?>
      <?php $field($k, $org, $long); ?>
    <?php endforeach; ?>
  </fieldset>

  <fieldset>
    <legend><?= te('docs.org.section.vat_ru') ?></legend>
    <p class="form-hint"><?= te('docs.settings.vat_ru_hint') ?></p>
    <label><?= te('docs.org.vat_nds_kind') ?> <code class="muted">{org.vat_nds_kind}</code>
      <select name="org[vat_nds_kind]">
        <?php foreach (DocsConfig::VAT_NDS_KINDS as $kind): ?>
          <option value="<?= e($kind) ?>"<?= ($org['vat_nds_kind'] ?? '') === $kind ? ' selected' : '' ?>>
            <?= te('docs.org.vat_nds_kind.' . $kind) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="check">
      <input type="hidden" name="org[vat_price_includes]" value="0">
      <input type="checkbox" name="org[vat_price_includes]" value="1"<?= ($org['vat_price_includes'] ?? '1') === '1' ? ' checked' : '' ?>>
      <?= te('docs.org.vat_price_includes') ?>
    </label>
    <p class="form-hint"><?= te('docs.org.vat_price_includes_hint') ?></p>
  </fieldset>

  <fieldset>
    <legend><?= te('docs.settings.sec_stamp') ?></legend>
    <p class="form-hint"><?= te('docs.settings.stamp_hint') ?></p>
    <label><?= te('docs.org.signature') ?> <code class="muted">{org.signature}</code>
      <input name="org[signature]" value="<?= e($org['signature'] ?? '') ?>" maxlength="500"
             placeholder="<?= te('docs.sample.org.signature') ?>">
    </label>
    <?php if (($org['signature'] ?? '') !== '' && html_safe_url($org['signature'])): ?>
      <p><img src="<?= e($org['signature']) ?>" alt="" style="height:1.5cm;max-width:8cm"></p>
    <?php endif; ?>
    <label><?= te('docs.settings.signature_upload') ?>
      <input type="file" name="signature_file" accept="image/png">
    </label>
    <label class="check">
      <input type="checkbox" name="signature_remove" value="1">
      <?= te('docs.settings.signature_remove') ?>
    </label>
    <label><?= te('docs.org.stamp') ?> <code class="muted">{org.stamp}</code>
      <input name="org[stamp]" value="<?= e($org['stamp'] ?? '') ?>" maxlength="500"
             placeholder="<?= te('docs.sample.org.stamp') ?>">
    </label>
    <?php if (($org['stamp'] ?? '') !== '' && html_safe_url($org['stamp'])): ?>
      <p><img src="<?= e($org['stamp']) ?>" alt="" style="height:2.5cm;max-width:8cm"></p>
    <?php endif; ?>
    <label><?= te('docs.settings.stamp_upload') ?>
      <input type="file" name="stamp_file" accept="image/png">
    </label>
    <label class="check">
      <input type="checkbox" name="stamp_remove" value="1">
      <?= te('docs.settings.stamp_remove') ?>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('docs.settings.sec_qr') ?></legend>
    <label class="check">
      <input type="checkbox" name="qr_archive" value="1"<?= $qrArchive ? ' checked' : '' ?>>
      <?= te('docs.settings.qr_archive') ?>
    </label>
    <p class="form-hint"><?= te('docs.settings.qr_hint') ?></p>
    <?php if (!$qrLib): ?>
      <p class="flash flash-warn"><?= te('docs.settings.qr_no_lib') ?></p>
    <?php endif; ?>
    <label class="check" style="margin-top:.75rem">
      <input type="checkbox" name="fill_templates" value="1"<?= !empty($fillTemplates) ? ' checked' : '' ?>>
      <?= te('docs.settings.fill_templates') ?>
    </label>
    <p class="form-hint"><?= te('docs.settings.fill_templates_hint') ?></p>
    <label style="margin-top:.75rem"><?= te('docs.settings.dadata_key') ?>
      <input type="password" name="dadata_api_key" value="" autocomplete="new-password"
             placeholder="<?= $dadataKey !== '' ? te('docs.settings.dadata_key_set') : te('docs.settings.dadata_key_empty') ?>">
    </label>
    <p class="form-hint"><?= te('docs.settings.dadata_key_hint') ?></p>
    <?php if ($dadataKey !== ''): ?>
      <label class="check">
        <input type="checkbox" name="dadata_api_key_clear" value="1">
        <?= te('docs.settings.dadata_key_clear') ?>
      </label>
    <?php endif; ?>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>
