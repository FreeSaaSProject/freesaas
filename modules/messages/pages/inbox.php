<?php
declare(strict_types=1);

$uid = MessagesOwner::userId();
$filter = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'unread' => !empty($_GET['unread']),
    'kind' => (string)($_GET['kind'] ?? ''),
    'account_id' => (int)($_GET['account_id'] ?? 0),
];
$chats = MessagesRepository::chats($uid, $filter);
$accounts = MessagesRepository::accounts($uid);
$hits = $filter['q'] !== '' ? MessagesRepository::searchMessages($uid, $filter['q']) : [];
$rows = MessagesUi::inboxRows($uid, $chats);
$found = [];
$searchQueries = MessagesSearch::stringList($_GET['queries'] ?? []);
$searchAccountIds = MessagesSearch::intList($_GET['accounts'] ?? []);
if ($searchAccountIds === [] && (int)$filter['account_id'] > 0) {
    $searchAccountIds[] = (int)$filter['account_id'];
}
$searchError = '';
$searchJob = false;
if ($filter['q'] !== '' && !empty($_GET['go'])) {
    $searchQueries = MessagesSearch::mergeTyped($searchQueries, $filter['q']);
    if ($searchQueries === []) {
        $searchError = t('messages.find.need_query');
    } elseif ($searchAccountIds === []) {
        $searchError = t('messages.find.need_where');
    } else {
        $searchJob = true;
    }
}
$searchPlan = $filter['q'] !== ''
    ? MessagesSearch::plan($uid, $filter['q'], null, $searchQueries, $searchAccountIds)
    : ['q' => '', 'queries' => [], 'accounts' => []];
if (AgentHttp::wantsJson()) {
    if ($filter['q'] !== '') {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        set_time_limit(120);
        $found = MessagesFind::search($uid, $filter['q'], $searchQueries, $searchAccountIds);
    }
    AgentHttp::emit([
        'ok' => true,
        'rows' => $rows,
        'chats' => $chats,
        'accounts' => $accounts,
        'hits' => $hits,
        'found' => $found,
        'owner_id' => $uid,
        'shared' => MessagesOwner::isShared($uid),
    ]);
}
View::render('inbox', [
    'title' => t('messages.inbox.title'),
    'chats' => $chats,
    'rows' => $rows,
    'accounts' => $accounts,
    'hits' => $hits,
    'found' => $found,
    'filter' => $filter,
    'searchJob' => $searchJob,
    'searchPlan' => $searchPlan,
    'searchQueries' => $searchQueries,
    'searchAccountIds' => $searchAccountIds,
    'searchError' => $searchError,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('messages.menu.inbox'), 'current' => true],
    ]),
], 'layout', 'messages');
