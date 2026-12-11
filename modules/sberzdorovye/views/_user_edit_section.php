<?php
declare(strict_types=1);
/** @var array<string, mixed> $sberzdorovyeDoc */
/** @var list<array<string, mixed>> $sberzdorovyeProducts */
$selectedProduct = (int)($sberzdorovyeDoc['PRIMARY_PRODUCT_ID'] ?? 0);
?>
<fieldset class="card" style="margin-top:16px">
    <legend><?php te('sberzdorovye.user_edit.title'); ?></legend>
    <input type="hidden" name="sberzdorovye_present" value="1">

    <div class="form-row">
        <label>
            <input type="checkbox" name="sberzdorovye_booking_enabled" value="1"<?= !empty($sberzdorovyeDoc['BOOKING_ENABLED']) ? ' checked' : '' ?>>
            <?php te('sberzdorovye.user_edit.booking_enabled'); ?>
        </label>
    </div>

    <div class="form-row">
        <label for="sb_ext_id"><?php te('sberzdorovye.user_edit.external_id'); ?></label>
        <input id="sb_ext_id" type="text" name="sberzdorovye_external_id" value="<?= e((string)($sberzdorovyeDoc['EXTERNAL_ID'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="sb_prof_url"><?php te('sberzdorovye.user_edit.profile_url'); ?></label>
        <input id="sb_prof_url" type="url" name="sberzdorovye_profile_url" value="<?= e((string)($sberzdorovyeDoc['PROFILE_URL'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="sb_spec"><?php te('sberzdorovye.user_edit.specialty'); ?></label>
        <input id="sb_spec" type="text" name="sberzdorovye_specialty" value="<?= e((string)($sberzdorovyeDoc['SPECIALTY'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="sb_primary_prod"><?php te('sberzdorovye.user_edit.primary_product'); ?></label>
        <select id="sb_primary_prod" name="sberzdorovye_primary_product_id">
            <option value="0"><?php te('sberzdorovye.user_edit.primary_product_none'); ?></option>
            <?php foreach ($sberzdorovyeProducts as $prod): ?>
                <?php $pid = (int)($prod['ID'] ?? 0); ?>
                <option value="<?= $pid ?>"<?= $pid === $selectedProduct ? ' selected' : '' ?>>
                    <?= e((string)($prod['NAME'] ?? ('#' . $pid))) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
</fieldset>
