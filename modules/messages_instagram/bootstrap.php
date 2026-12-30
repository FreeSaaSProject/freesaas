<?php
declare(strict_types=1);

require_once base_path('modules/messages/lib/MessagesProviders.php');
require_once base_path('modules/messages/lib/MessagesEdgeBridge.php');
require_once __DIR__ . '/lib/MessagesInstagramProvider.php';

MessagesInstagramProvider::register();
EventBus::on('messages.provider.seed', [MessagesInstagramProvider::class, 'onSeed']);
EventBus::on('messages.provider.send', [MessagesInstagramProvider::class, 'onSend']);
EventBus::on('messages.provider.history', [MessagesInstagramProvider::class, 'onHistory']);
EventBus::on('messages.provider.photos', [MessagesInstagramProvider::class, 'onPhotos']);
EventBus::on('messages.provider.find', [MessagesInstagramProvider::class, 'onFind']);
EventBus::on('messages.provider.open', [MessagesInstagramProvider::class, 'onOpen']);
EventBus::on('messages.provider.policy', [MessagesInstagramProvider::class, 'onPolicy']);

EdgeHosts::registerService(MessagesInstagramProvider::SERVICE, [
    'module' => 'messages_instagram',
    'label' => 'messages_instagram.edge.service',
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
        'id' => 'messages_instagram',
        'weight' => 43,
        'html' => MessagesInstagramProvider::edgeHtml(),
    ];
    return $payload;
});
