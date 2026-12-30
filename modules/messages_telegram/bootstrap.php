<?php
declare(strict_types=1);

require_once base_path('modules/messages/lib/MessagesProviders.php');
require_once base_path('modules/messages/lib/MessagesEdgeBridge.php');
require_once __DIR__ . '/lib/MessagesTelegramProvider.php';

MessagesTelegramProvider::register();
EventBus::on('messages.provider.seed', [MessagesTelegramProvider::class, 'onSeed']);
EventBus::on('messages.provider.send', [MessagesTelegramProvider::class, 'onSend']);
EventBus::on('messages.provider.history', [MessagesTelegramProvider::class, 'onHistory']);
EventBus::on('messages.provider.photos', [MessagesTelegramProvider::class, 'onPhotos']);
EventBus::on('messages.provider.find', [MessagesTelegramProvider::class, 'onFind']);
EventBus::on('messages.provider.open', [MessagesTelegramProvider::class, 'onOpen']);
EventBus::on('messages.provider.policy', [MessagesTelegramProvider::class, 'onPolicy']);

EdgeHosts::registerService(MessagesTelegramProvider::SERVICE, [
    'module' => 'messages_telegram',
    'label' => 'messages_telegram.edge.service',
    'max_inflight' => 2,
]);

EventBus::on('core.edge_hosts.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!isset($payload['sections']) || !is_array($payload['sections'])) {
        $payload['sections'] = [];
    }
    $payload['sections'][] = [
        'id' => 'messages_telegram',
        'weight' => 41,
        'html' => MessagesTelegramProvider::edgeHtml(),
    ];
    return $payload;
});
