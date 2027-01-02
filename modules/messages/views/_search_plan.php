<?php
declare(strict_types=1);
/** @var string $searchAction */
/** @var string $searchQ */
/** @var array<string,mixed> $searchPlan */
/** @var array<string,string> $searchHidden */
/** @var string $searchError */
/** @var bool $searchCustom */
$searchAction = (string)($searchAction ?? '/messages/find');
$searchQ = (string)($searchQ ?? '');
$searchPlan = is_array($searchPlan ?? null) ? $searchPlan : ['queries' => [], 'accounts' => []];
$searchHidden = is_array($searchHidden ?? null) ? $searchHidden : [];
if (MessagesOwner::viewingOther() && !isset($searchHidden['owner_id'])) {
    $searchHidden['owner_id'] = (string)MessagesOwner::userId();
}
$searchError = (string)($searchError ?? '');
$searchCustom = !empty($searchCustom);
$queries = is_array($searchPlan['queries'] ?? null) ? $searchPlan['queries'] : [];
$accounts = is_array($searchPlan['accounts'] ?? null) ? $searchPlan['accounts'] : [];
$searchLabel = $searchCustom ? 'messages.find.alias' : 'messages.find.placeholder';
$searchPlaceholder = $searchCustom ? 'messages.find.alias_ph' : 'messages.find.placeholder';
?>
<?php if ($searchError !== ''): ?><p class="flash-error"><?= e($searchError) ?></p><?php endif; ?>
<form class="messages-plan" method="get" action="<?= e($searchAction) ?>">
  <?php foreach ($searchHidden as $name => $value): ?>
    <input type="hidden" name="<?= e((string)$name) ?>" value="<?= e((string)$value) ?>">
  <?php endforeach; ?>
  <input type="hidden" name="go" value="1">
  <label class="messages-plan-q">
    <span><?= te($searchLabel) ?></span>
    <input type="search" name="q" value="<?= e($searchQ) ?>" placeholder="<?= te($searchPlaceholder) ?>">
  </label>
  <?php if ($queries !== []): ?>
    <fieldset>
      <legend><?= te('messages.find.queries') ?></legend>
      <div class="messages-plan-picks">
        <?php foreach ($queries as $row): ?>
          <label class="messages-pick">
            <input type="checkbox" name="queries[]" value="<?= e((string)$row['value']) ?>"<?= !empty($row['checked']) ? ' checked' : '' ?>>
            <span><?= e((string)$row['value']) ?></span>
          </label>
        <?php endforeach; ?>
      </div>
    </fieldset>
  <?php endif; ?>
  <fieldset>
    <legend><?= te('messages.find.where') ?></legend>
    <div class="messages-plan-picks">
      <?php foreach ($accounts as $account): ?>
        <label class="messages-pick">
          <input type="checkbox" name="accounts[]" value="<?= (int)$account['id'] ?>"<?= !empty($account['checked']) ? ' checked' : '' ?>>
          <span><?= e((string)$account['label']) ?></span>
        </label>
      <?php endforeach; ?>
    </div>
  </fieldset>
  <div class="page-actions"><button type="submit"><?= te('messages.find.run') ?></button></div>
</form>
