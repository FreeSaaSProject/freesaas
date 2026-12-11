<?php
declare(strict_types=1);
/** @var array<string, mixed> $napopravkuDoc */
/** @var list<array<string, mixed>> $napopravkuProducts */
$selectedProduct = (int)($napopravkuDoc['PRIMARY_PRODUCT_ID'] ?? 0);
?>
<fieldset class="card" style="margin-top:16px">
    <legend><?php te('napopravku.user_edit.title'); ?></legend>
    <input type="hidden" name="napopravku_present" value="1">

    <div class="form-row">
        <label>
            <input type="checkbox" name="napopravku_booking_enabled" value="1"<?= !empty($napopravkuDoc['BOOKING_ENABLED']) ? ' checked' : '' ?>>
            <?php te('napopravku.user_edit.booking_enabled'); ?>
        </label>
    </div>

    <div class="form-row">
        <label for="np_ext_id"><?php te('napopravku.user_edit.external_id'); ?></label>
        <input id="np_ext_id" type="text" name="napopravku_external_id" value="<?= e((string)($napopravkuDoc['EXTERNAL_ID'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="np_prof_url"><?php te('napopravku.user_edit.profile_url'); ?></label>
        <input id="np_prof_url" type="url" name="napopravku_profile_url" value="<?= e((string)($napopravkuDoc['PROFILE_URL'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="np_spec"><?php te('napopravku.user_edit.specialty'); ?></label>
        <input id="np_spec" type="text" name="napopravku_specialty" value="<?= e((string)($napopravkuDoc['SPECIALTY'] ?? '')) ?>">
    </div>

    <div class="form-row">
        <label for="np_primary_prod"><?php te('napopravku.user_edit.primary_product'); ?></label>
        <select id="np_primary_prod" name="napopravku_primary_product_id">
            <option value="0"><?php te('napopravku.user_edit.primary_product_none'); ?></option>
            <?php foreach ($napopravkuProducts as $prod): ?>
                <?php $pid = (int)($prod['ID'] ?? 0); ?>
                <option value="<?= $pid ?>"<?= $pid === $selectedProduct ? ' selected' : '' ?>>
                    <?= e((string)($prod['NAME'] ?? ('#' . $pid))) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
</fieldset>
