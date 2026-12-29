<?php
declare(strict_types=1);
/** @var array<string,mixed>|null $row */
/** @var array<string,array<string,mixed>> $closing */
/** @var int $instanceId */
/** @var bool $canClose */
$pdfLink = static fn(string $kind): string => '<a class="btn-secondary btn-sm" href="/docs-tochka/pdf/' . $instanceId
    . '?kind=' . e($kind) . '" data-nav-no-ret>' . te('docs_tochka.action.pdf') . '</a>';
$closeForm = static function (string $kind, bool $again) use ($instanceId): string {
    return '<form method="post" action="/docs-tochka/closing/' . $instanceId . '" class="docs-tochka-inline">'
        . '<input type="hidden" name="kind" value="' . e($kind) . '">'
        . '<button type="submit" class="btn-secondary btn-sm" data-confirm="'
        . e(t($again ? 'docs_tochka.closing.recreate_confirm' : 'docs_tochka.closing.create_confirm')) . '">'
        . te('docs_tochka.closing.' . ($again ? 'recreate.' : 'create.') . $kind) . '</button></form>';
};
?>
<section class="card" style="margin-top:1rem">
  <h3 style="margin-top:0"><?= te('docs_tochka.section.title') ?></h3>
  <?php if ($row !== null): ?>
    <p>
      <span class="muted"><?= te('docs_tochka.section.document_id') ?>:</span>
      <code><?= e((string)($row['document_id'] ?? '')) ?></code>
    </p>
    <p>
      <span class="muted"><?= te('docs_tochka.section.status') ?>:</span>
      <?= e(DocsTochkaInvoicesRepository::statusLabel((string)($row['status'] ?? ''))) ?>
    </p>
    <?php if ((float)($row['total_amount'] ?? 0) > 0): ?>
      <p>
        <span class="muted"><?= te('docs_tochka.section.amount') ?>:</span>
        <?= e(number_format((float)$row['total_amount'], 2, '.', ' ')) ?>
        <?php if ((float)($row['total_nds'] ?? 0) > 0): ?>
          (<?= te('docs_tochka.section.nds') ?> <?= e(number_format((float)$row['total_nds'], 2, '.', ' ')) ?>)
        <?php endif; ?>
        · <?= e(DocsConfig::vatLabel((string)($row['nds_kind'] ?? ''))) ?>
      </p>
    <?php endif; ?>
    <?php if (trim((string)$row['document_id']) !== ''): ?>
      <p><?= $pdfLink('invoice') ?></p>
    <?php endif; ?>
    <?php if (trim((string)($row['last_error'] ?? '')) !== ''): ?>
      <p class="flash flash-warn"><?= e((string)$row['last_error']) ?></p>
    <?php endif; ?>
    <?php if ((int)($row['dt_update'] ?? 0) > 0): ?>
      <p class="muted"><?= te('docs_tochka.section.updated', ['date' => I18n::formatDate((int)$row['dt_update'], 'datetime')]) ?></p>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($closing !== [] || $canClose): ?>
    <h4><?= te('docs_tochka.closing.title') ?></h4>
    <?php foreach ($closing as $kind => $c): ?>
      <div class="docs-tochka-closing">
        <span><?= te('docs_tochka.closing.item', [
            'kind' => t('docs_tochka.kind.' . $kind),
            'number' => (string)$c['doc_number'],
            'date' => I18n::formatDate((int)strtotime((string)$c['doc_date']), 'date'),
            'amount' => number_format((float)$c['total_amount'], 2, '.', ' '),
        ]) ?></span>
        <?= $pdfLink((string)$kind) ?>
        <?php if ($canClose): ?><?= $closeForm((string)$kind, true) ?><?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($canClose): ?>
      <div class="docs-tochka-closing">
        <?php foreach (DocsTochkaClosingRepository::KINDS as $kind): ?>
          <?php if (!isset($closing[$kind])): ?><?= $closeForm($kind, false) ?><?php endif; ?>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <p class="form-hint"><?= te('docs_tochka.closing.hint') ?></p>
  <?php endif; ?>
</section>
