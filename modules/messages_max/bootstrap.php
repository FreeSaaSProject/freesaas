<?php
declare(strict_types=1);

require_once base_path('modules/messages/lib/MessagesProviders.php');
require_once __DIR__ . '/lib/MessagesMaxProvider.php';

MessagesMaxProvider::register();
EventBus::on('messages.provider.seed', [MessagesMaxProvider::class, 'onSeed']);
EventBus::on('messages.provider.send', [MessagesMaxProvider::class, 'onSend']);
EventBus::on('messages.provider.history', [MessagesMaxProvider::class, 'onHistory']);
EventBus::on('messages.provider.names', [MessagesMaxProvider::class, 'onNames']);
EventBus::on('messages.provider.photos', [MessagesMaxProvider::class, 'onPhotos']);
EventBus::on('messages.provider.find', [MessagesMaxProvider::class, 'onFind']);
EventBus::on('messages.provider.open', [MessagesMaxProvider::class, 'onOpen']);
EventBus::on('messages.provider.policy', [MessagesMaxProvider::class, 'onPolicy']);

EdgeHosts::registerService(MessagesMaxProvider::SERVICE, [
    'module' => 'messages_max',
    'label' => 'messages_max.edge.service',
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
        'id' => 'messages_max',
        'weight' => 40,
        'html' => MessagesMaxProvider::edgeHostsSectionHtml(),
    ];
    return $payload;
});
