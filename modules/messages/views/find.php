<?php
declare(strict_types=1);
/** @var string $q */
/** @var list<array<string,mixed>> $people */
/** @var string $error */
/** @var bool $searchJob */
/** @var array<string,mixed> $searchPlan */
/** @var list<string> $searchQueries */
/** @var list<int> $searchAccountIds */
/** @var string $searchError */
$searchJob = !empty($searchJob);
$searchQ = $q;
$searchPlan = is_array($searchPlan ?? null) ? $searchPlan : [];
$searchQueries = is_array($searchQueries ?? null) ? $searchQueries : [];
$searchAccountIds = is_array($searchAccountIds ?? null) ? $searchAccountIds : [];
$searchError = (string)($searchError ?? '');
$searchAccountId = count($searchAccountIds) === 1 ? (int)$searchAccountIds[0] : 0;
?>
<div class="messages-app"<?= $searchJob ? ' data-messages-search data-has-rows="0"' : '' ?>>
  <header class="messages-app-head">
    <h1><?= te('messages.find.title') ?></h1>
    <p class="muted"><?= te('messages.find.lede') ?></p>
  </header>
  <?php require __DIR__ . '/_chrome.php'; ?>
  <?php if ($error !== ''): ?><p class="flash-error"><?= e($error) ?></p><?php endif; ?>
  <?php if ($q === ''): ?>
    <form class="messages-filters" method="get" action="/messages/find">
      <?php if (MessagesOwner::viewingOther()): ?><input type="hidden" name="owner_id" value="<?= (int)MessagesOwner::userId() ?>"><?php endif; ?>
      <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('messages.find.placeholder') ?>">
      <button type="submit"><?= te('messages.find.title') ?></button>
    </form>
  <?php else: ?>
    <?php
      $searchAction = '/messages/find';
      $searchHidden = MessagesOwner::viewingOther() ? ['owner_id' => (string)MessagesOwner::userId()] : [];
      require __DIR__ . '/_search_plan.php';
    ?>
  <?php endif; ?>
  <?php if ($searchJob): ?>
    <p class="messages-empty" id="messages-search-empty" hidden><?= te('messages.find.empty') ?></p>
    <div id="messages-found"></div>
    <?php require __DIR__ . '/_search_job.php'; ?>
  <?php endif; ?>
</div>
