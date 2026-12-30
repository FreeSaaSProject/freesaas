<?php
declare(strict_types=1);

$uid = MessagesOwner::userId();
$chatId = (int)($_GET['chat_id'] ?? 0);
$contactId = (int)($_GET['contact_id'] ?? 0);
$limit = (int)($_GET['limit'] ?? 40);
$page = [
    'before_at' => (int)($_GET['before_at'] ?? 0),
    'before_id' => (int)($_GET['before_id'] ?? 0),
    'after_at' => (int)($_GET['after_at'] ?? 0),
    'limit' => $limit,
];
$gap = false;
$from = 0;
$to = 0;
$channel = '';
$channelLabel = '';
if ($contactId > 0) {
    MessagesOwner::requireOwned(MessagesContacts::find($uid, $contactId));
    $messages = MessagesPhotos::withMessages($uid, MessagesRepository::contactMessages($uid, $contactId, $page));
    $labels = [];
    foreach (MessagesContacts::links($uid, $contactId) as $link) {
        $labels[] = MessagesUi::channelLabel((string)$link['PROVIDER']);
    }
    $channelLabel = implode(', ', array_values(array_unique($labels)));
} else {
    $chat = MessagesOwner::requireOwned(MessagesRepository::chat($uid, $chatId));
    if (!MessagesPolicy::chatOpen($chat)) {
        throw new RuntimeException(t('messages.err.not_found'));
    }
    $messages = MessagesPhotos::withMessages($uid, MessagesRepository::messages($uid, $chatId, $page));
    $gap = (int)$chat['HISTORY_GAP'] === 1;
    $from = (int)$chat['HISTORY_FROM'];
    $to = (int)$chat['HISTORY_TO'];
    $account = MessagesRepository::account($uid, (int)$chat['ACCOUNT_ID']);
    $channel = is_array($account) ? (string)$account['PROVIDER'] : '';
    $channelLabel = $channel !== '' ? MessagesUi::channelLabel($channel) : '';
}
$cursor = null;
if ($messages !== []) {
    $first = $messages[0];
    $cursor = ['before_at' => (int)$first['SENT_AT'], 'before_id' => (int)$first['ID']];
}
if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'messages' => $messages,
        'channel' => $channel,
        'channel_label' => $channelLabel,
        'next' => $cursor,
        'history' => ['from' => $from, 'to' => $to, 'gap' => $gap],
        'note' => t('messages.agent.untrusted'),
    ]);
}
redirect('/messages');
