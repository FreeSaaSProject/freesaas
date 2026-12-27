<?php
declare(strict_types=1);
/** @var string $assistant_name */
$assistant_name = isset($assistant_name) ? (string)$assistant_name : AssistantConfig::displayName();
?>
<label><?= te('assistant.settings.name') ?>
  <input name="assistant_name"
         value="<?= e($assistant_name) ?>"
         maxlength="<?= (int)AssistantConfig::NAME_MAX_LEN ?>"
         autocomplete="off"
         placeholder="<?= te('assistant.default_name') ?>">
  <span class="field-hint muted"><?= te('assistant.settings.name_hint') ?></span>
</label>
