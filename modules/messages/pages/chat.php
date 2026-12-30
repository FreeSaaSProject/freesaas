<?php
declare(strict_types=1);

$uid = MessagesOwner::userId();
$id = (int)Router::param('id');
$error = '';
$flash = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'send') {
            if (!Auth::can('messages.send')) {
                throw new RuntimeException(t('messages.err.forbidden'));
            }
            MessagesOwner::assertAgentMaySend();
            $queued = MessagesOutbox::enqueue($uid, $id, (string)($_POST['text'] ?? ''), (string)($_POST['reply_to'] ?? ''));
            if (AgentHttp::wantsJson()) {
                $result = MessagesOutbox::agentResult($queued);
                if (empty($result['ok'])) {
                    AgentHttp::error($result['error'] !== '' ? $result['error'] : t('messages.err.send'), 409, $result);
                }
                AgentHttp::emit($result);
            }
            redirect('/messages/chat/' . $id);
        } elseif ($action === 'draft') {
            MessagesRepository::saveDraft($uid, $id, (string)($_POST['text'] ?? ''), (string)($_POST['reply_to'] ?? ''));
            $flash = t('messages.draft.saved');
        } elseif ($action === 'history') {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $loaded = MessagesHistory::load($uid, $id);
            if (empty($loaded['ok'])) {
                throw new RuntimeException((string)($loaded['error'] ?: t('messages.err.history')));
            }
            redirect('/messages/chat/' . $id);
        } elseif ($action === 'disconnect') {
            MessagesPolicy::disconnect($uid, $id);
            redirect('/messages');
        } elseif ($action === 'unlink') {
            MessagesContacts::detachChat($uid, $id);
            redirect('/messages/chat/' . $id);
        } elseif ($action === 'react') {
            $chat = MessagesOwner::requireOwned(MessagesRepository::chat($uid, $id));
            $caps = MessagesIngest::chatCaps($chat);
            if (empty($caps['react'])) {
                throw new RuntimeException(t('messages.err.readonly'));
            }
            $payload = EventBus::emit('messages.provider.react', [
                'chat' => $chat,
                'message_ext' => (string)($_POST['message_ext'] ?? ''),
                'emoji' => (string)($_POST['emoji'] ?? ''),
                'handled' => false,
            ]);
            if (empty($payload['handled'])) {
                throw new RuntimeException(t('messages.err.react'));
            }
            redirect('/messages/chat/' . $id);
        } else {
            throw new InvalidArgumentException(t('messages.err.action'));
        }
    } catch (Throwable $e) {
        AgentHttp::rethrowIfCapture($e);
        $error = $e->getMessage();
    }
}

try {
    $chat = MessagesOwner::requireOwned(MessagesRepository::chat($uid, $id));
    if (!MessagesPolicy::chatOpen($chat)) {
        throw new RuntimeException(t('messages.err.not_found'));
    }
} catch (Throwable $e) {
    http_response_code(404);
    echo e($e->getMessage());
    return;
}
MessagesRepository::markLocalRead($uid, $id);
$account = MessagesRepository::account($uid, (int)$chat['ACCOUNT_ID']);
$beforeAt = (int)($_GET['before_at'] ?? 0);
$beforeId = (int)($_GET['before_id'] ?? 0);
$messages = MessagesPhotos::withMessages($uid, MessagesRepository::messages($uid, $id, [
    'before_at' => $beforeAt,
    'before_id' => $beforeId,
    'limit' => 50,
]));
if ($beforeAt > 0 && $messages === []) {
    redirect('/messages/chat/' . $id);
}
$oldestStored = MessagesRepository::oldestMessage($uid, $id);
$pageOldest = $messages[0] ?? null;
$atStoredStart = $messages === [] || (is_array($oldestStored) && is_array($pageOldest) && (int)$oldestStored['ID'] === (int)$pageOldest['ID']);
$provider = is_array($account) ? (string)$account['PROVIDER'] : '';
if ((int)$chat['HISTORY_GAP'] !== 1 && in_array($provider, ['max', 'telegram', 'whatsapp', 'instagram'], true) && MessagesRepository::messageCount($uid, $id) <= 1) {
    MessagesIngest::setHistoryGap($uid, $id, true);
    $chat['HISTORY_GAP'] = 1;
}
$canLoadOlder = $beforeAt < 1 && (int)$chat['HISTORY_GAP'] === 1 && $atStoredStart;
$canPageOlder = is_array($pageOldest) && !$atStoredStart;
$caps = MessagesIngest::chatCaps($chat);
$draft = MessagesRepository::draft($uid, $id);
MessagesOutbox::settleChat($uid, $id);
$pending = MessagesOutbox::forChat($uid, $id);
$replyTo = trim((string)($_GET['reply_to'] ?? ($draft['REPLY_TO'] ?? '')));
$catchUp = $beforeAt < 1 && MessagesHistory::needsRefresh($uid, $id);

if (AgentHttp::wantsJson()) {
    if ($error !== '') {
        AgentHttp::error($error, 400);
    }
    AgentHttp::emit([
        'ok' => true,
        'chat' => $chat,
        'account' => $account,
        'channel' => is_array($account) ? (string)$account['PROVIDER'] : '',
        'channel_label' => is_array($account) ? MessagesUi::channelLabel((string)$account['PROVIDER']) : '',
        'caps' => $caps,
        'messages' => $messages,
        'pending' => $pending,
        'draft' => $draft,
        'history' => [
            'from' => (int)$chat['HISTORY_FROM'],
            'to' => (int)$chat['HISTORY_TO'],
            'gap' => (int)$chat['HISTORY_GAP'] === 1,
        ],
    ]);
}

View::render('chat', [
    'title' => (string)$chat['TITLE'],
    'chat' => $chat,
    'account' => $account,
    'messages' => $messages,
    'caps' => $caps,
    'draft' => $draft,
    'pending' => $pending,
    'replyTo' => $replyTo,
    'error' => $error,
    'flash' => $flash,
    'canLoadOlder' => $canLoadOlder,
    'canPageOlder' => $canPageOlder,
    'beforeAt' => $beforeAt,
    'catchUp' => $catchUp,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('messages.menu.inbox'), 'href' => '/messages'],
        ['label' => (string)$chat['TITLE'], 'current' => true],
    ]),
], 'layout', 'messages');
