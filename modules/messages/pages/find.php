<?php
declare(strict_types=1);

$uid = MessagesOwner::userId();
$error = '';
$q = trim((string)($_GET['q'] ?? $_POST['q'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'open') {
            $chat = MessagesFind::open(
                $uid,
                (int)($_POST['account_id'] ?? 0),
                (string)($_POST['peer_ext'] ?? ''),
                (string)($_POST['name'] ?? ''),
                (string)($_POST['phone'] ?? ''),
                (string)($_POST['chat_ext'] ?? ''),
                (string)($_POST['kind'] ?? 'direct'),
                (int)($_POST['contact_id'] ?? 0)
            );
            if (AgentHttp::wantsJson()) {
                $account = MessagesRepository::account($uid, (int)$chat['ACCOUNT_ID']);
                AgentHttp::emit([
                    'ok' => true,
                    'chat' => $chat,
                    'channel' => is_array($account) ? (string)$account['PROVIDER'] : '',
                    'channel_label' => is_array($account) ? MessagesUi::channelLabel((string)$account['PROVIDER']) : '',
                ]);
            }
            redirect('/messages/chat/' . (int)$chat['ID']);
        }
        throw new InvalidArgumentException(t('messages.err.action'));
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$people = [];
$searchQueries = MessagesSearch::stringList($_GET['queries'] ?? []);
$searchAccountIds = MessagesSearch::intList($_GET['accounts'] ?? $_GET['account_ids'] ?? []);
if ($searchAccountIds === [] && (int)($_GET['account_id'] ?? 0) > 0) {
    $searchAccountIds[] = (int)$_GET['account_id'];
}
if (AgentHttp::wantsJson()) {
    if ($q !== '' || $searchQueries !== []) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        set_time_limit(120);
        $people = MessagesFind::search($uid, $q, $searchQueries, $searchAccountIds);
    }
    AgentHttp::emit([
        'ok' => $error === '',
        'error' => $error,
        'query' => $q,
        'people' => $people,
        'note' => t('messages.agent.untrusted'),
    ]);
}

$searchError = '';
$searchJob = false;
if ($q !== '' && !empty($_GET['go'])) {
    $searchQueries = MessagesSearch::mergeTyped($searchQueries, $q);
    if ($searchQueries === []) {
        $searchError = t('messages.find.need_query');
    } elseif ($searchAccountIds === []) {
        $searchError = t('messages.find.need_where');
    } else {
        $searchJob = true;
    }
}
$searchPlan = MessagesSearch::plan($uid, $q, null, $searchQueries, $searchAccountIds);

View::render('find', [
    'title' => t('messages.find.title'),
    'q' => $q,
    'people' => $people,
    'error' => $error,
    'searchJob' => $searchJob,
    'searchPlan' => $searchPlan,
    'searchQueries' => $searchQueries,
    'searchAccountIds' => $searchAccountIds,
    'searchError' => $searchError,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('messages.menu.contacts'), 'href' => '/messages/contacts'],
        ['label' => t('messages.find.title'), 'current' => true],
    ]),
], 'layout', 'messages');
