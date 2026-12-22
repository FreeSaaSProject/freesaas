<?php
declare(strict_types=1);
/** @var array<string,mixed>|null $row */
/** @var bool $is_new */
/** @var int $prefill_material */
/** @var list<array<string,mixed>> $materials */
/** @var list<array<string,mixed>> $channels */
/** @var list<array<string,mixed>> $hashtags */
/** @var list<array<string,mixed>> $assets */
$row = $row ?? [];
$selectedTags = array_map('intval', $row['hashtag_ids'] ?? []);
$assetIds = [];
$mediaIds = [];
foreach ($row['media'] ?? [] as $m) {
    if ((int)($m['asset_id'] ?? 0) > 0) {
        $assetIds[] = (int)$m['asset_id'];
    }
    if ((int)($m['media_attachment_id'] ?? 0) > 0) {
        $mediaIds[] = (int)$m['media_attachment_id'];
    }
}
$publishLocal = '';
if (!empty($row['publish_at'])) {
    $publishLocal = date('Y-m-d\TH:i', (int)$row['publish_at']);
}
?>
<form method="post" class="form-grid form-wide">
  <?= Csrf::field() ?>
  <fieldset>
    <legend><?= te('social.post.sec.main') ?></legend>
    <label><?= te('social.post.field.material') ?>
      <select name="material_id">
        <option value="0">—</option>
        <?php foreach ($materials as $m): ?>
          <option value="<?= (int)$m['id'] ?>"<?= (int)($row['material_id'] ?? $prefill_material) === (int)$m['id'] ? ' selected' : '' ?>><?= e((string)$m['title']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('social.post.field.channel') ?>
      <select name="channel_id">
        <option value="0">—</option>
        <?php foreach ($channels as $ch): ?>
          <option value="<?= (int)$ch['id'] ?>"<?= (int)($row['channel_id'] ?? 0) === (int)$ch['id'] ? ' selected' : '' ?>><?= e((string)$ch['name']) ?> (<?= e((string)$ch['driver']) ?>)</option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('social.post.field.locale') ?>
      <input type="text" name="locale" maxlength="16" value="<?= e((string)($row['locale'] ?? '')) ?>">
    </label>
    <label><?= te('social.post.field.format') ?>
      <select name="format">
        <?php foreach (SocialPostsRepository::FORMATS as $f): ?>
          <option value="<?= e($f) ?>"<?= (string)($row['format'] ?? 'text') === $f ? ' selected' : '' ?>><?= te('social.format.' . $f) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('social.post.field.title') ?>
      <input type="text" name="title" maxlength="255" value="<?= e((string)($row['title'] ?? '')) ?>">
    </label>
    <label><?= te('social.post.field.author_name') ?>
      <input type="text" name="author_name" maxlength="255" value="<?= e((string)($row['author_name'] ?? '')) ?>">
      <span class="field-hint muted"><?= te('social.post.field.author_name_hint') ?></span>
    </label>
    <label><?= te('social.post.field.status') ?>
      <select name="content_status">
        <?php foreach (SocialPostsRepository::CONTENT_STATUSES as $st): ?>
          <option value="<?= e($st) ?>"<?= (string)($row['content_status'] ?? 'draft') === $st ? ' selected' : '' ?>><?= te('social.status.' . $st) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('social.post.sec.body') ?></legend>
    <label><?= te('social.post.field.body') ?>
      <textarea name="body" rows="6"><?= e((string)($row['body'] ?? '')) ?></textarea>
    </label>
    <label><?= te('social.post.field.html_body') ?>
      <textarea name="html_body" rows="8"><?= e((string)($row['html_body'] ?? '')) ?></textarea>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('social.post.sec.seo') ?></legend>
    <label><?= te('social.post.field.seo_title') ?>
      <input type="text" name="seo_title" maxlength="255" value="<?= e((string)($row['seo_title'] ?? '')) ?>">
    </label>
    <label><?= te('social.post.field.seo_description') ?>
      <textarea name="seo_description" rows="2"><?= e((string)($row['seo_description'] ?? '')) ?></textarea>
    </label>
    <label><?= te('social.post.field.slug') ?>
      <input type="text" name="slug" maxlength="255" value="<?= e((string)($row['slug'] ?? '')) ?>">
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('social.post.sec.schedule') ?></legend>
    <label><?= te('social.post.field.publish_at') ?>
      <input type="datetime-local" name="publish_at" value="<?= e($publishLocal) ?>">
    </label>
    <label><?= te('social.post.field.timezone') ?>
      <input type="text" name="timezone" maxlength="64" value="<?= e((string)($row['timezone'] ?? 'UTC')) ?>">
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('social.post.field.hashtags') ?></legend>
    <?php if ($hashtags === []): ?>
      <p class="muted"><?= te('social.hashtags.empty') ?></p>
    <?php else: ?>
      <div class="resp-checks">
        <?php foreach ($hashtags as $h): ?>
          <label class="check">
            <input type="checkbox" name="hashtag_ids[]" value="<?= (int)$h['id'] ?>"<?= in_array((int)$h['id'], $selectedTags, true) ? ' checked' : '' ?>>
            #<?= e((string)$h['name']) ?>
          </label>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </fieldset>

  <fieldset>
    <legend><?= te('social.post.sec.media') ?></legend>
    <label><?= te('social.post.field.media_ids') ?>
      <input type="text" name="media_attachment_ids" value="<?= e(implode(',', $mediaIds)) ?>">
      <span class="field-hint muted"><?= te('social.post.field.media_ids_hint') ?></span>
    </label>
    <label><?= te('social.post.field.asset_ids') ?>
      <input type="text" name="asset_ids" value="<?= e(implode(',', $assetIds)) ?>">
      <span class="field-hint muted"><?= te('social.post.field.asset_ids_hint') ?></span>
    </label>
    <?php if ($assets !== []): ?>
      <p class="muted"><?= te('social.post.assets_available') ?>
        <?php foreach ($assets as $a): ?>
          #<?= (int)$a['id'] ?> <?= e((string)$a['title']) ?>;
        <?php endforeach; ?>
      </p>
    <?php endif; ?>
  </fieldset>

  <fieldset>
    <legend><?= te('social.post.sec.utm') ?></legend>
    <label><?= te('social.post.field.utm_source') ?>
      <input type="text" name="utm_source" maxlength="64" value="<?= e((string)($row['utm_source'] ?? '')) ?>">
    </label>
    <label><?= te('social.post.field.utm_medium') ?>
      <input type="text" name="utm_medium" maxlength="64" value="<?= e((string)($row['utm_medium'] ?? '')) ?>">
    </label>
    <label><?= te('social.post.field.utm_campaign') ?>
      <input type="text" name="utm_campaign" maxlength="128" value="<?= e((string)($row['utm_campaign'] ?? '')) ?>">
    </label>
  </fieldset>

  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('core.common.save') ?></button>
    <?php /* Preview works for any status and shows the form as typed (nothing is saved). */ ?>
    <button type="submit" class="btn-secondary" formaction="/social/posts/<?= (int)($row['id'] ?? 0) ?>/preview" formtarget="_blank" formnovalidate><?= te('social.preview.button') ?></button>
    <a class="btn-secondary" href="<?= !empty($row['id']) ? '/social/posts/' . (int)$row['id'] : '/social/board' ?>"><?= te('core.common.cancel') ?></a>
  </div>
</form>
