<?php
declare(strict_types=1);

$uid = MessagesOwner::userId();
$id = (int)Router::param('id');
$error = '';

$contact = MessagesContacts::find($uid, $id);
if ($contact === null) {
    http_response_code(404);
    echo e(t('messages.err.not_found'));
    return;
}
$links = MessagesContacts::links($uid, $id);
$selectedChat = (int)($_GET['chat_id'] ?? $_POST['chat_id'] ?? 0);
$selectedLink = null;
foreach ($links as $link) {
    if ((int)$link['CHAT_ID'] === $selectedChat) {
        $selectedLink = $link;
        break;
    }
}
if ($selectedChat > 0 && $selectedLink === null) {
    $selectedChat = 0;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'send') {
            if (!Auth::can('messages.send')) {
                throw new RuntimeException(t('messages.err.forbidden'));
            }
            MessagesOwner::assertAgentMaySend();
            $chatId = (int)($_POST['chat_id'] ?? 0);
            $owned = false;
            foreach ($links as $link) {
                if ((int)$link['CHAT_ID'] === $chatId) {
                    $owned = true;
                    break;
                }
            }
            if (!$owned) {
                throw new InvalidArgumentException(t('messages.err.not_found'));
            }
            $queued = MessagesOutbox::enqueue($uid, $chatId, (string)($_POST['text'] ?? ''), (string)($_POST['reply_to'] ?? ''));
            if (AgentHttp::wantsJson()) {
                $result = MessagesOutbox::agentResult($queued);
                if (empty($result['ok'])) {
                    AgentHttp::error($result['error'] !== '' ? $result['error'] : t('messages.err.send'), 409, $result);
                }
                AgentHttp::emit($result);
            }
            redirect('/messages/contact/' . $id . '?chat_id=' . $chatId);
        } elseif ($action === 'contact_create_client') {
            $clientId = MessagesClients::createAndLink($uid, $id);
            $contact = MessagesContacts::find($uid, $id) ?? $contact;
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'client_id' => $clientId, 'contact_id' => $id]);
            }
            redirect('/messages/contact/' . $id);
        } elseif ($action === 'unlink') {
            $chatId = (int)($_POST['chat_id'] ?? 0);
            $owned = false;
            foreach ($links as $link) {
                if ((int)$link['CHAT_ID'] === $chatId) {
                    $owned = true;
                    break;
                }
            }
            if (!$owned) {
                throw new InvalidArgumentException(t('messages.err.not_found'));
            }
            MessagesContacts::detachChat($uid, $chatId, $id);
            redirect('/messages/contact/' . $id);
        } else {
            throw new InvalidArgumentException(t('messages.err.action'));
        }
    } catch (Throwable $e) {
        AgentHttp::rethrowIfCapture($e);
        $error = $e->getMessage();
    }
}

$messages = [];
$caps = [];
$draft = null;
$pending = [];
$replyTo = trim((string)($_GET['reply_to'] ?? ''));
$canLoadOlder = false;
if ($selectedChat > 0) {
    $chat = MessagesOwner::requireOwned(MessagesRepository::chat($uid, $selectedChat));
    MessagesRepository::markLocalRead($uid, $selectedChat);
    $messages = MessagesPhotos::withMessages($uid, MessagesRepository::messages($uid, $selectedChat, ['limit' => 60]));
    foreach ($messages as &$message) {
        $message['KIND'] = (string)$chat['KIND'];
    }
    unset($message);
    $caps = MessagesIngest::chatCaps($chat);
    $draft = MessagesRepository::draft($uid, $selectedChat);
    MessagesOutbox::settleChat($uid, $selectedChat);
    $pending = MessagesOutbox::forChat($uid, $selectedChat);
    if ($replyTo === '') {
        $replyTo = trim((string)($draft['REPLY_TO'] ?? ''));
    }
    $oldestStored = MessagesRepository::oldestMessage($uid, $selectedChat);
    $pageOldest = $messages[0] ?? null;
    $atStoredStart = $messages === [] || (is_array($oldestStored) && is_array($pageOldest) && (int)$oldestStored['ID'] === (int)$pageOldest['ID']);
    $account = MessagesRepository::account($uid, (int)$chat['ACCOUNT_ID']);
    $provider = is_array($account) ? (string)$account['PROVIDER'] : '';
    if ((int)$chat['HISTORY_GAP'] !== 1 && in_array($provider, ['max', 'telegram', 'whatsapp', 'instagram'], true) && MessagesRepository::messageCount($uid, $selectedChat) <= 1) {
        MessagesIngest::setHistoryGap($uid, $selectedChat, true);
        $chat['HISTORY_GAP'] = 1;
    }
    $canLoadOlder = (int)$chat['HISTORY_GAP'] === 1 && $atStoredStart;
} else {
    $messages = MessagesPhotos::withMessages($uid, MessagesRepository::contactMessages($uid, $id, ['limit' => 60]));
    foreach (MessagesContacts::mailLines($uid, $contact) as $mail) {
        $messages[] = $mail;
    }
    usort($messages, static function (array $a, array $b): int {
        return ((int)$a['SENT_AT'] <=> (int)$b['SENT_AT']) ?: ((int)$a['ID'] <=> (int)$b['ID']);
    });
}

$searchOpen = !empty($_GET['find']);
$searchQ = trim((string)($_GET['q'] ?? ''));
$searchQueries = MessagesSearch::stringList($_GET['queries'] ?? []);
$searchAccountIds = MessagesSearch::intList($_GET['accounts'] ?? []);
$searchError = '';
$searchJob = false;
if ($searchOpen && !empty($_GET['go'])) {
    $searchQueries = MessagesSearch::mergeTyped($searchQueries, $searchQ);
    if ($searchQueries === []) {
        $searchError = t('messages.find.need_query');
    } elseif ($searchAccountIds === []) {
        $searchError = t('messages.find.need_where');
    } else {
        $searchJob = true;
    }
}
$searchPlan = MessagesSearch::plan($uid, $searchQ, $contact, $searchQueries, $searchAccountIds);
$catchUp = $selectedChat > 0 && MessagesHistory::needsRefresh($uid, $selectedChat);

if (AgentHttp::wantsJson()) {
    if ($error !== '') {
        AgentHttp::error($error, 400);
    }
    AgentHttp::emit([
        'ok' => true,
        'contact' => $contact,
        'links' => array_map(static function (array $link): array {
            $link['channel_label'] = MessagesUi::channelLabel((string)$link['PROVIDER']);
            return $link;
        }, $links),
        'messages' => $messages,
        'chat_id' => $selectedChat,
    ]);
}

View::render('contact', [
    'title' => (string)$contact['NAME'],
    'contact' => $contact,
    'links' => $links,
    'messages' => $messages,
    'selectedChat' => $selectedChat,
    'selectedLink' => $selectedLink,
    'caps' => $caps,
    'draft' => $draft,
    'pending' => $pending,
    'replyTo' => $replyTo,
    'canLoadOlder' => $canLoadOlder,
    'error' => $error,
    'searchOpen' => $searchOpen,
    'searchJob' => $searchJob,
    'searchQ' => $searchQ,
    'searchPlan' => $searchPlan,
    'searchQueries' => $searchQueries,
    'searchAccountIds' => $searchAccountIds,
    'searchError' => $searchError,
    'clientsOn' => MessagesClients::ready(),
    'clientsCanCreate' => MessagesClients::canCreate(),
    'catchUp' => $catchUp,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('messages.menu.contacts'), 'href' => '/messages/contacts'],
        ['label' => (string)$contact['NAME'], 'current' => true],
    ]),
], 'layout', 'messages');
