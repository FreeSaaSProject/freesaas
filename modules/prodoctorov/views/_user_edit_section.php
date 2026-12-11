<?php
declare(strict_types=1);
/** @var array<string, mixed> $prodoctorovDoc */
/** @var list<array<string, mixed>> $prodoctorovProducts */
$selectedProduct = (int)($prodoctorovDoc['PRIMARY_PRODUCT_ID'] ?? 0);
?>
<fieldset class="card" style="margin-top:16px">
    <legend><?php te('prodoctorov.user_edit.title'); ?></legend>
    <input type="hidden" name="prodoctorov_present" value="1">

    <div class="form-row">
        <label>
            <input type="checkbox" name="prodoctorov_booking_enabled" value="1"<?= !empty($prodoctorovDoc['BOOKING_ENABLED']) ? ' checked' : '' ?>>
            <?php te('prodoctorov.user_edit.booking_enabled'); ?>
        </label>
    </div>

    <div class="form-row">
        <label for="pd_ext_id"><?php te('prodoctorov.user_edit.external_id'); ?></label>
        <input id="pd_ext_id" type="text" name="prodoctorov_external_id" value="<?= e((string)($prodoctorovDoc['EXTERNAL_ID'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="pd_prof_url"><?php te('prodoctorov.user_edit.profile_url'); ?></label>
        <input id="pd_prof_url" type="url" name="prodoctorov_profile_url" value="<?= e((string)($prodoctorovDoc['PROFILE_URL'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="pd_spec"><?php te('prodoctorov.user_edit.specialty'); ?></label>
        <input id="pd_spec" type="text" name="prodoctorov_specialty" value="<?= e((string)($prodoctorovDoc['SPECIALTY'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="pd_primary_prod"><?php te('prodoctorov.user_edit.primary_product'); ?></label>
        <select id="pd_primary_prod" name="prodoctorov_primary_product_id">
            <option value="0"><?php te('prodoctorov.user_edit.primary_product_none'); ?></option>
            <?php foreach ($prodoctorovProducts as $prod): ?>
                <?php $pid = (int)($prod['ID'] ?? 0); ?>
                <option value="<?= $pid ?>"<?= $pid === $selectedProduct ? ' selected' : '' ?>>
                    <?= e((string)($prod['NAME'] ?? ('#' . $pid))) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="form-row">
        <label for="pd_age_min"><?php te('prodoctorov.user_edit.age_min'); ?></label>
        <input id="pd_age_min" type="number" min="0" max="99" name="prodoctorov_age_min" value="<?= (int)($prodoctorovDoc['AGE_MIN'] ?? 0) ?>">
    </div>

    <div class="form-row">
        <label for="pd_age_max"><?php te('prodoctorov.user_edit.age_max'); ?></label>
        <input id="pd_age_max" type="number" min="1" max="120" name="prodoctorov_age_max" value="<?= (int)($prodoctorovDoc['AGE_MAX'] ?? 99) ?>">
    </div>
</fieldset>
