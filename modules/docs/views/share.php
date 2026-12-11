<?php
declare(strict_types=1);
/** @var array<string,mixed> $row */
/** @var string $html */
/** @var bool $isDraft */
/** @var string $error */
/** @var string $message */
?>
<style>
  .docs-share-wrap { max-width: 900px; margin: 0 auto; }
  .docs-share-bar { display: flex; flex-wrap: wrap; gap: .6rem; align-items: center; justify-content: space-between; margin-bottom: 1rem; }
  .docs-share-sheet { background: #fff; color: #111; border: 1px solid #ddd; border-radius: 6px; padding: 1.5rem; margin-bottom: 1.25rem; }
  .docs-share-ack { border: 1px solid #d0d7de; border-radius: 6px; padding: 1rem 1.25rem; background: #f8fafc; }
  .docs-share-ack--done { border-color: #2e7d32; background: #eef7ee; }
  @media print {
    .docs-share-bar, .docs-share-ack, .flash { display: none !important; }
    .docs-share-sheet { border: none; padding: 0; }
  }
</style>

<div class="docs-share-wrap">
  <div class="docs-share-bar">
    <div>
      <strong><?= e((string)$row['def_name']) ?> #<?= (int)$row['id'] ?></strong>
      <?php if ($isDraft): ?>
        <span class="badge"><?= te('docs.share.draft_badge') ?></span>
      <?php endif; ?>
    </div>
    <button type="button" class="btn-secondary" onclick="window.print()"><?= te('docs.share.print') ?></button>
  </div>

  <?php if ($message !== ''): ?>
    <div class="flash flash-ok"><?= e($message) ?></div>
  <?php endif; ?>
  <?php if ($error !== ''): ?>
    <div class="flash flash-err"><?= e($error) ?></div>
  <?php endif; ?>

  <div class="docs-share-sheet">
    <?= $html ?>
  </div>

  <?php if ((int)$row['dt_client_ack'] > 0): ?>
    <div class="docs-share-ack docs-share-ack--done">
      <strong><?= te('docs.share.acked_title') ?></strong><br>
      <?= e((string)$row['client_ack_name']) ?> — <?= e(I18n::formatDate((int)$row['dt_client_ack'], 'datetime')) ?>
      <?php if (trim((string)$row['client_ack_note']) !== ''): ?>
        <div style="margin-top:.4rem"><?= e_nl((string)$row['client_ack_note']) ?></div>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <form method="post" class="docs-share-ack">
      <h3 style="margin-top:0"><?= te('docs.share.ack_heading') ?></h3>
      <p class="muted"><?= te('docs.share.ack_hint') ?></p>
      <label><?= te('docs.share.ack_name') ?> *
        <input type="text" name="ack_name" required maxlength="255" placeholder="<?= te('docs.share.ack_name_ph') ?>">
      </label>
      <label><?= te('docs.share.ack_note') ?>
        <textarea name="ack_note" rows="2" maxlength="2000" placeholder="<?= te('docs.share.ack_note_ph') ?>"></textarea>
      </label>
      <div class="page-actions">
        <button type="submit" class="btn-primary"><?= te('docs.share.ack_btn') ?></button>
      </div>
    </form>
  <?php endif; ?>
</div>
