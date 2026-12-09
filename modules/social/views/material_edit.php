<?php
declare(strict_types=1);
/** @var array<string,mixed>|null $row */
/** @var bool $is_new */
$row = $row ?? [];
$sourcesText = '';
if (!empty($row['sources']) && is_array($row['sources'])) {
    $lines = [];
    foreach ($row['sources'] as $s) {
        if (is_array($s) && isset($s['url'])) {
            $lines[] = (string)$s['url'];
        } elseif (is_string($s)) {
            $lines[] = $s;
        }
    }
    $sourcesText = implode("\n", $lines);
}
$tagsText = '';
if (!empty($row['tags']) && is_array($row['tags'])) {
    $bits = [];
    foreach ($row['tags'] as $t) {
        if (is_array($t)) {
            $bits[] = (string)($t['name'] ?? '');
        } else {
            $bits[] = (string)$t;
        }
    }
    $tagsText = implode(', ', array_filter($bits));
}
$expAt = (int)($row['experience_at'] ?? 0);
$verAt = (int)($row['last_verified_at'] ?? 0);
?>
<form method="post" class="form-grid form-wide">
  <?= Csrf::field() ?>
  <fieldset>
    <legend><?= te('social.material.sec.main') ?></legend>
    <label><?= te('social.material.field.title') ?>
      <input type="text" name="title" required maxlength="255" value="<?= e((string)($row['title'] ?? '')) ?>">
    </label>
    <label><?= te('social.material.field.summary') ?>
      <textarea name="summary" rows="3" maxlength="500"><?= e((string)($row['summary'] ?? '')) ?></textarea>
      <span class="field-hint muted"><?= te('social.material.field.summary_hint') ?></span>
    </label>
    <label><?= te('social.material.field.description') ?>
      <textarea name="description" rows="3"><?= e((string)($row['description'] ?? '')) ?></textarea>
    </label>
    <label><?= te('social.material.field.author_name') ?>
      <input type="text" name="author_name" maxlength="255" value="<?= e((string)($row['author_name'] ?? '')) ?>">
      <span class="field-hint muted"><?= te('social.material.field.author_name_hint') ?></span>
    </label>
    <label><?= te('social.material.field.status') ?>
      <select name="status">
        <?php foreach (SocialMaterialsRepository::STATUSES as $st): ?>
          <option value="<?= e($st) ?>"<?= (string)($row['status'] ?? 'idea') === $st ? ' selected' : '' ?>><?= te('social.status.' . $st) ?></option>
        <?php endforeach; ?>
      </select>
      <span class="field-hint muted"><?= te('social.material.field.status_hint') ?></span>
    </label>
    <label><?= te('social.material.field.editorial_status') ?>
      <select name="editorial_status">
        <?php foreach (SocialMaterialsRepository::EDITORIAL_STATUSES as $st): ?>
          <option value="<?= e($st) ?>"<?= (string)($row['editorial_status'] ?? 'unreviewed') === $st ? ' selected' : '' ?>><?= te('social.editorial.' . $st) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('social.material.field.editorial_reason') ?>
      <textarea name="editorial_reason" rows="2"><?= e((string)($row['editorial_reason'] ?? '')) ?></textarea>
    </label>
    <label><?= te('social.material.field.priority') ?>
      <input type="number" name="priority" min="-100" max="100" value="<?= (int)($row['priority'] ?? 0) ?>">
    </label>
    <label><?= te('social.material.field.editorial_score') ?>
      <input type="number" name="editorial_score" min="-100" max="100" value="<?= (int)($row['editorial_score'] ?? 0) ?>">
    </label>
    <label><?= te('social.material.field.fact_status') ?>
      <select name="fact_status">
        <?php foreach (SocialMaterialsRepository::FACT_STATUSES as $fs): ?>
          <option value="<?= e($fs) ?>"<?= (string)($row['fact_status'] ?? '') === $fs ? ' selected' : '' ?>>
            <?= $fs === '' ? te('social.fact.none') : te('social.fact.' . $fs) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('social.material.field.experience_at') ?>
      <input type="date" name="experience_at" value="<?= $expAt > 0 ? e(date('Y-m-d', $expAt)) : '' ?>">
    </label>
    <label><?= te('social.material.field.last_verified_at') ?>
      <input type="date" name="last_verified_at" value="<?= $verAt > 0 ? e(date('Y-m-d', $verAt)) : '' ?>">
    </label>
    <label><?= te('social.material.field.material_kind') ?>
      <select name="material_kind">
        <?php foreach (SocialMaterialsRepository::MATERIAL_KINDS as $kind): ?>
          <?php if ($kind === '') { continue; } ?>
          <option value="<?= e($kind) ?>"<?= (string)($row['material_kind'] ?? 'source') === $kind ? ' selected' : '' ?>>
            <?= te('social.kind.' . $kind) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('social.material.field.tags') ?>
      <input type="text" name="tags" value="<?= e($tagsText) ?>" placeholder="<?= te('social.material.field.tags_hint') ?>">
      <span class="field-hint muted"><?= te('social.material.field.tags_dict_hint') ?></span>
    </label>
    <?php if (!empty($row['dt_create'])): ?>
      <p class="muted"><?= te('social.material.col.created') ?>: <?= e(date('d.m.Y H:i', (int)$row['dt_create'])) ?></p>
    <?php endif; ?>
  </fieldset>
  <fieldset>
    <legend><?= te('social.material.sec.source') ?></legend>
    <label><?= te('social.material.field.source_text') ?>
      <textarea name="source_text" rows="10"><?= e((string)($row['source_text'] ?? '')) ?></textarea>
    </label>
    <label><?= te('social.material.field.sources') ?>
      <textarea name="sources" rows="3"><?= e($sourcesText) ?></textarea>
      <span class="field-hint muted"><?= te('social.material.field.sources_hint') ?></span>
    </label>
    <label><?= te('social.material.field.editorial_notes') ?>
      <textarea name="editorial_notes" rows="3"><?= e((string)($row['editorial_notes'] ?? '')) ?></textarea>
    </label>
  </fieldset>
  <fieldset>
    <legend><?= te('social.material.sec.provenance') ?></legend>
    <label><?= te('social.material.field.source_agent') ?>
      <input type="text" name="source_agent" maxlength="128" value="<?= e((string)($row['source_agent'] ?? '')) ?>">
    </label>
    <label><?= te('social.material.field.source_session_ref') ?>
      <input type="text" name="source_session_ref" maxlength="255" value="<?= e((string)($row['source_session_ref'] ?? '')) ?>">
    </label>
    <label><?= te('social.material.field.source_repository') ?>
      <input type="text" name="source_repository" maxlength="255" value="<?= e((string)($row['source_repository'] ?? '')) ?>">
    </label>
    <label><?= te('social.material.field.source_commit') ?>
      <input type="text" name="source_commit" maxlength="64" value="<?= e((string)($row['source_commit'] ?? '')) ?>">
    </label>
    <label><?= te('social.material.field.source_module') ?>
      <input type="text" name="source_module" maxlength="64" value="<?= e((string)($row['source_module'] ?? '')) ?>">
    </label>
    <p class="field-hint muted"><?= te('social.material.sec.provenance_hint') ?></p>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="<?= !empty($row['id']) ? '/social/materials/' . (int)$row['id'] : '/social/backlog' ?>"><?= te('core.common.cancel') ?></a>
  </div>
</form>
