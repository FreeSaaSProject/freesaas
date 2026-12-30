<?php
declare(strict_types=1);
/** @var string $searchQ */
/** @var int $searchAccountId */
/** @var int $searchContactId */
/** @var list<string> $searchQueries */
/** @var list<int> $searchAccountIds */
$searchQ = (string)($searchQ ?? '');
$searchAccountId = (int)($searchAccountId ?? 0);
$searchContactId = (int)($searchContactId ?? 0);
$searchQueries = is_array($searchQueries ?? null) ? $searchQueries : [];
$searchAccountIds = is_array($searchAccountIds ?? null) ? $searchAccountIds : [];
?>
<?= View::capture('_longjob_panel', [
    'longjobId' => 'messages-search',
    'longjobTitle' => t('messages.longjob.search_title'),
    'longjobDualBars' => false,
    'longjobShowBytes' => false,
], 'core') ?>
<?= View::capture('_longjob_panel', [
    'longjobId' => 'messages-connect',
    'longjobTitle' => t('messages.longjob.connect_title'),
    'longjobDualBars' => false,
    'longjobShowBytes' => false,
], 'core') ?>
<script>
  window.MESSAGES_CSRF = <?= json_encode(class_exists('Csrf', false) ? Csrf::token() : '', JSON_UNESCAPED_UNICODE) ?>;
  window.MESSAGES_SEARCH = <?= json_encode([
      'run' => true,
      'q' => $searchQ,
      'queries' => array_values($searchQueries),
      'account_id' => $searchAccountId,
      'account_ids' => array_values($searchAccountIds),
      'contact_id' => $searchContactId,
      'title' => t('messages.longjob.search_title'),
      'connect_title' => t('messages.longjob.connect_title'),
      'connect_empty' => t('messages.find.pick_empty'),
  ], JSON_UNESCAPED_UNICODE) ?>;
  window.MESSAGES_I18N = <?= json_encode([
      'starting' => t('core.longjob.starting'),
      'badJson' => t('core.longjob.bad_json'),
      'abort' => t('core.longjob.abort'),
      'ok' => t('core.longjob.ok'),
      'done' => t('core.longjob.done_title'),
      'error' => t('core.longjob.error_title'),
  ], JSON_UNESCAPED_UNICODE) ?>;
</script>
