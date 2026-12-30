<?php
declare(strict_types=1);

require_once base_path('modules/messages/lib/MessagesProviders.php');
require_once base_path('modules/messages/lib/MessagesEdgeBridge.php');
require_once __DIR__ . '/lib/MessagesWhatsappProvider.php';

MessagesWhatsappProvider::register();
EventBus::on('messages.provider.seed', [MessagesWhatsappProvider::class, 'onSeed']);
EventBus::on('messages.provider.send', [MessagesWhatsappProvider::class, 'onSend']);
EventBus::on('messages.provider.history', [MessagesWhatsappProvider::class, 'onHistory']);
EventBus::on('messages.provider.photos', [MessagesWhatsappProvider::class, 'onPhotos']);
EventBus::on('messages.provider.find', [MessagesWhatsappProvider::class, 'onFind']);
EventBus::on('messages.provider.open', [MessagesWhatsappProvider::class, 'onOpen']);
EventBus::on('messages.provider.policy', [MessagesWhatsappProvider::class, 'onPolicy']);

EdgeHosts::registerService(MessagesWhatsappProvider::SERVICE, [
    'module' => 'messages_whatsapp',
    'label' => 'messages_whatsapp.edge.service',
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
        'id' => 'messages_whatsapp',
        'weight' => 42,
        'html' => MessagesWhatsappProvider::edgeHtml(),
    ];
    return $payload;
});
