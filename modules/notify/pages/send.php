<?php
declare(strict_types=1);

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$message = '';
$error = '';
$results = [];

$in = $isPost ? $_POST : $_GET;
$clientId = (int)($in['client_id'] ?? 0);
$userId = (int)($in['user_id'] ?? 0);
$chat = (int)($in['bot_chat_id'] ?? 0);
// A client outside this user's access is the same as no client.
$clientName = $clientId > 0 ? NotifyPick::clientName($clientId) : '';
$staff = NotifyPick::staff();
$chats = NotifyPick::chats();
$to = (string)($in['to'] ?? '');
if ($clientId > 0) {
    $to = 'client';
} elseif ($userId > 0) {
    $to = 'staff';
} elseif ($chat > 0) {
    $to = 'chat';
} elseif (!in_array($to, ['client', 'staff', 'chat'], true)) {
    $to = NotifyPick::canSearchClients() ? 'client' : 'staff';
}
$person = $to === 'client' ? $clientName : ($to === 'staff' ? ($staff[(string)$userId] ?? '') : ($chats['#' . $chat] ?? ''));

if ($isPost) {
    if ($clientId > 0 && $clientName === '') {
        $error = t('notify.err.recipient');
    } else {
        $res = NotifySend::send($_POST);
        $results = $res['results'];
        if ($res['ok']) {
            $message = t('notify.send.ok');
        } else {
            $error = (string)$res['error'];
        }
    }
}

$options = [];
if ($person !== '') {
    $pii = $to !== 'client' || ClientsRepository::canViewPii();
    foreach (NotifySend::options(['client_id' => $clientId, 'user_id' => $userId, 'bot_chat_id' => $chat]) as $o) {
        // A messenger id says nothing to people; contacts follow the rights of the card they come from.
        $show = in_array($o['channel'], ['sms', 'email'], true) && $pii && ($to !== 'staff' || Auth::can('core.users'));
        $o['address'] = $show ? $o['address'] : '';
        $o['why'] = $o['ok'] ? '' : NotifyText::reason($o['why']);
        $options[] = $o;
    }
}
$q = trim((string)($_GET['q'] ?? ''));
$found = $to === 'client' && $q !== '' ? NotifyPick::clients($q) : [];

if (AgentHttp::wantsJson()) {
    if ($error !== '') {
        AgentHttp::error($error, 400);
    }
    AgentHttp::emit([
        'ok' => true,
        'message' => $message,
        'results' => $results,
        'recipient' => $person,
        'channels' => $options,
        'clients' => $found,
        'staff' => $to === 'staff' ? $staff : [],
        'chats' => $to === 'chat' ? $chats : [],
    ]);
}

View::render('send', [
    'title' => t('notify.send.title'),
    'message' => $message,
    'error' => $error,
    'results' => $results,
    'to' => $to,
    'person' => $person,
    'recipient' => ['client_id' => $clientId, 'user_id' => $userId, 'bot_chat_id' => $chat],
    'options' => $options,
    'staff' => $staff,
    'chats' => $chats,
    'q' => $q,
    'found' => $found,
    'draft' => $isPost && $message === '' ? $_POST : [],
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('notify.menu.send'), 'current' => true],
    ]),
], 'layout', 'notify');
