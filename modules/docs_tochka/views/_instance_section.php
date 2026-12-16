<?php
declare(strict_types=1);
/** @var array<string,mixed> $row */
?>
<section class="card" style="margin-top:1rem">
  <h3 style="margin-top:0"><?= te('docs_tochka.section.title') ?></h3>
  <p>
    <span class="muted"><?= te('docs_tochka.section.document_id') ?>:</span>
    <code><?= e((string)($row['document_id'] ?? '')) ?></code>
  </p>
  <p>
    <span class="muted"><?= te('docs_tochka.section.status') ?>:</span>
    <?= e((string)($row['status'] ?? '')) ?>
    <?php if (trim((string)($row['payment_status'] ?? '')) !== ''): ?>
      · <?= e((string)$row['payment_status']) ?>
    <?php endif; ?>
  </p>
  <?php if ((float)($row['total_amount'] ?? 0) > 0): ?>
    <p>
      <span class="muted"><?= te('docs_tochka.section.amount') ?>:</span>
      <?= e(number_format((float)$row['total_amount'], 2, '.', ' ')) ?>
      <?php if ((float)($row['total_nds'] ?? 0) > 0): ?>
        (<?= te('docs_tochka.section.nds') ?> <?= e(number_format((float)$row['total_nds'], 2, '.', ' ')) ?>)
      <?php endif; ?>
      · <?= e((string)($row['nds_kind'] ?? '')) ?>
    </p>
  <?php endif; ?>
  <?php if (trim((string)($row['last_error'] ?? '')) !== ''): ?>
    <p class="flash flash-warn"><?= e((string)$row['last_error']) ?></p>
  <?php endif; ?>
  <?php if ((int)($row['dt_update'] ?? 0) > 0): ?>
    <p class="muted"><?= te('docs_tochka.section.updated', ['date' => I18n::formatDate((int)$row['dt_update'], 'datetime')]) ?></p>
  <?php endif; ?>
</section>
