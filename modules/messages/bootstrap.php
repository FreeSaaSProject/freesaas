<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/MessagesOwner.php';
require_once __DIR__ . '/lib/MessagesProviders.php';
require_once __DIR__ . '/lib/MessagesDeviceAuth.php';
require_once __DIR__ . '/lib/MessagesRepository.php';
require_once __DIR__ . '/lib/MessagesContacts.php';
require_once __DIR__ . '/lib/MessagesClients.php';
require_once __DIR__ . '/lib/MessagesIngest.php';
require_once __DIR__ . '/lib/MessagesOutbox.php';
require_once __DIR__ . '/lib/MessagesAssistantPreview.php';
require_once __DIR__ . '/lib/MessagesWorker.php';
require_once __DIR__ . '/lib/MessagesUi.php';
require_once __DIR__ . '/lib/MessagesFind.php';
require_once __DIR__ . '/lib/MessagesEdgeBridge.php';
require_once __DIR__ . '/lib/MessagesHistory.php';
require_once __DIR__ . '/lib/MessagesPhotos.php';
MessagesPhotos::register();
require_once __DIR__ . '/lib/MessagesSearch.php';
require_once __DIR__ . '/lib/MessagesConnect.php';
require_once __DIR__ . '/lib/MessagesPolicy.php';
require_once __DIR__ . '/lib/MessagesTriggers.php';

Assets::register('messages', [
    'css' => ['messages.css'],
    'js' => ['messages.js'],
]);

BulkActions::register('messages_contacts', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'messages.view',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => MessagesContacts::deleteByIds(MessagesOwner::userId(), $ids), 'skipped' => []];
    },
]);

LongJob::register(MessagesHistory::TYPE, [
    'module' => 'messages',
    'permission' => 'messages.view',
    'defaults' => ['tick_seconds' => 25],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 40],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [MessagesHistory::class, 'onStart'],
    'tick' => [MessagesHistory::class, 'tick'],
]);

LongJob::register(MessagesHistory::TYPE_PHOTOS, [
    'module' => 'messages',
    'permission' => 'messages.view',
    'defaults' => ['tick_seconds' => 25],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 40],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [MessagesHistory::class, 'onPhotosStart'],
    'tick' => [MessagesHistory::class, 'photosTick'],
]);

LongJob::register(MessagesSearch::TYPE, [
    'module' => 'messages',
    'permission' => 'messages.view',
    'defaults' => ['tick_seconds' => 25],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 40],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [MessagesSearch::class, 'onStart'],
    'tick' => [MessagesSearch::class, 'tick'],
]);

LongJob::register(MessagesConnect::TYPE, [
    'module' => 'messages',
    'permission' => 'messages.view',
    'defaults' => ['tick_seconds' => 40],
    'contexts' => [
        'ui' => ['tick_seconds' => 40],
        'cli' => ['tick_seconds' => 50],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [MessagesConnect::class, 'onStart'],
    'tick' => [MessagesConnect::class, 'tick'],
]);

ModuleManager::registerMenuGroup('messages.menu.group', 415, '/messages', '💬');

$pages = [
    '/messages' => ['methods' => ['GET'], 'permission' => 'messages.view', 'file' => 'inbox.php'],
    '/messages/history' => ['methods' => ['GET'], 'permission' => 'messages.view', 'file' => 'history.php'],
    '/messages/contacts' => ['methods' => ['GET', 'POST'], 'permission' => 'messages.view', 'file' => 'contacts.php'],
    '/messages/settings' => ['methods' => ['GET', 'POST'], 'permission' => 'messages.manage', 'file' => 'settings.php'],
    '/messages/chat/{id}' => ['methods' => ['GET', 'POST'], 'permission' => 'messages.view', 'file' => 'chat.php'],
    '/messages/photo/{id}' => ['methods' => ['GET'], 'permission' => 'messages.view', 'file' => 'photo.php'],
    '/messages/longjob' => ['methods' => ['POST'], 'permission' => 'messages.view', 'file' => 'longjob.php'],
    '/messages/contact/{id}' => ['methods' => ['GET', 'POST'], 'permission' => 'messages.view', 'file' => 'contact.php'],
    '/messages/find' => ['methods' => ['GET', 'POST'], 'permission' => 'messages.view', 'file' => 'find.php'],
];
foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'messages',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/messages/pages/' . $file);
        },
    ]);
}

$worker = [
    '/agent/messages/hello' => ['GET', 'hello'],
    '/agent/messages/sync' => ['POST', 'sync'],
    '/agent/messages/events' => ['POST', 'events'],
    '/agent/messages/outbox' => ['GET', 'outbox'],
    '/agent/messages/ack' => ['POST', 'ack'],
];
foreach ($worker as $path => $def) {
    $op = $def[1];
    ModuleManager::registerRoute($path, [
        'module' => 'messages',
        'methods' => [$def[0]],
        'public' => true,
        'csrf' => false,
        'handler' => static function () use ($op): void {
            $messagesWorkerOp = $op;
            require base_path('modules/messages/pages/worker.php');
        },
    ]);
}

EventBus::on('assistant.write.preview', [MessagesAssistantPreview::class, 'onWritePreview']);

EventBus::on('core.user_edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
    $id = (int)($payload['id'] ?? $user['id'] ?? 0);
    $mailboxes = MessagesOwner::sharedMailboxes();
    if ($mailboxes === []) {
        return $payload;
    }
    $bound = $id > 0 ? MessagesOwner::workMailbox($id) : 0;
    $html = '<section class="card"><h2>' . e(t('messages.user_edit.sec')) . '</h2>'
        . '<p class="muted">' . e(t('messages.user_edit.hint')) . '</p>'
        . '<label>' . e(t('messages.user_edit.mailbox'))
        . '<select name="messages_work_mailbox">'
        . '<option value="0">' . e(t('messages.user_edit.mailbox_own')) . '</option>';
    foreach ($mailboxes as $mailbox) {
        if ($id > 0 && (int)$mailbox['id'] === $id) {
            continue;
        }
        $sel = (int)$mailbox['id'] === $bound ? ' selected' : '';
        $html .= '<option value="' . (int)$mailbox['id'] . '"' . $sel . '>' . e((string)$mailbox['name']) . '</option>';
    }
    $html .= '</select></label></section>';
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('core.user_edit.save', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    $id = (int)($payload['id'] ?? 0);
    if ($id > 0 && array_key_exists('messages_work_mailbox', $post)) {
        MessagesOwner::setWorkMailbox($id, (int)$post['messages_work_mailbox']);
    }
    return $payload;
});

EventBus::on('crm.deal.channel_actions', static function ($payload) {
    if (!is_array($payload) || !MessagesOwner::canUse() || !MessagesRepository::ready()) {
        return $payload;
    }
    $ids = [];
    foreach (is_array($payload['contacts'] ?? null) ? $payload['contacts'] : [] as $contact) {
        if (is_array($contact)) {
            $ids[] = (int)($contact['id'] ?? $contact['client_id'] ?? 0);
        }
    }
    $deal = is_array($payload['deal'] ?? null) ? $payload['deal'] : [];
    $ids[] = (int)($deal['client_id'] ?? $deal['CLIENT_ID'] ?? 0);
    $actions = is_array($payload['actions'] ?? null) ? $payload['actions'] : [];
    foreach (MessagesContacts::crmActions(MessagesOwner::userId(), $ids) as $action) {
        $actions[] = $action;
    }
    $payload['actions'] = $actions;
    return $payload;
});

EventBus::on('crm.deal.sections', static function ($payload) {
    if (!is_array($payload) || !MessagesOwner::canUse() || !MessagesRepository::ready()) {
        return $payload;
    }
    $ids = [];
    foreach (is_array($payload['contacts'] ?? null) ? $payload['contacts'] : [] as $contact) {
        if (is_array($contact)) {
            $ids[] = (int)($contact['id'] ?? $contact['client_id'] ?? 0);
        }
    }
    $deal = is_array($payload['deal'] ?? null) ? $payload['deal'] : [];
    $ids[] = (int)($deal['client_id'] ?? $deal['CLIENT_ID'] ?? 0);
    $dealId = (int)($payload['deal_id'] ?? $deal['id'] ?? $deal['ID'] ?? 0);
    if ($dealId > 0 && class_exists('CrmDealsRepository')) {
        foreach (CrmDealsRepository::contactLinks($dealId) as $link) {
            $ids[] = (int)($link['client_id'] ?? 0);
        }
    }
    $html = '';
    foreach (MessagesContacts::crmActions(MessagesOwner::userId(), $ids) as $action) {
        $html .= '<p><a href="' . e((string)$action['href']) . '">' . e((string)$action['label']) . '</a></p>';
    }
    if ($html !== '') {
        $payload['html'] = (string)($payload['html'] ?? '')
            . '<section class="card"><h2>' . e(t('messages.crm.section')) . '</h2>' . $html . '</section>';
    }
    return $payload;
});

Cron::register('messages.outbox_expire', [
    'module' => 'messages',
    'label' => 'messages.cron.expire',
    'every' => 5,
    'handler' => static function (): array {
        if (!MessagesRepository::ready()) {
            return ['ok' => true, 'processed' => 0];
        }
        $n = 0;
        foreach (Database::pdo()->query('SELECT DISTINCT ACCOUNT_ID FROM base_messages_outbox WHERE STATUS = 2') ?: [] as $row) {
            MessagesOutbox::expireLeases((int)$row['ACCOUNT_ID']);
            $n++;
        }
        return ['ok' => true, 'processed' => $n];
    },
]);
