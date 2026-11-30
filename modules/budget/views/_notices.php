<?php
declare(strict_types=1);
/**
 * Page notices of the budget (BudgetBranch::notices): e.g. the selected branch has no ledger accounts bound.
 *
 * @var list<array{code:string,message:string,links:list<array{href:string,label:string}>}> $notices
 */
foreach ((array)($notices ?? []) as $notice): ?>
  <div class="flash flash-warn bud-notice" role="status" data-bud-notice="<?= e((string)$notice['code']) ?>">
    <?= e((string)$notice['message']) ?>
    <?php foreach ((array)($notice['links'] ?? []) as $link): ?>
      <a href="<?= e((string)$link['href']) ?>"><?= e((string)$link['label']) ?></a>
    <?php endforeach; ?>
  </div>
<?php endforeach; ?>
