<?php
declare(strict_types=1);

require_once base_path('modules/messages/lib/MessagesProviders.php');
require_once base_path('modules/messages/lib/MessagesRepository.php');
require_once base_path('modules/messages/lib/MessagesContacts.php');
require_once base_path('modules/messages/lib/MessagesIngest.php');
require_once __DIR__ . '/lib/MessagesSimProvider.php';

MessagesSimProvider::register();
EventBus::on('messages.provider.seed', [MessagesSimProvider::class, 'onSeed']);
EventBus::on('messages.provider.sync', [MessagesSimProvider::class, 'onSync']);
EventBus::on('messages.provider.send', [MessagesSimProvider::class, 'onSend']);
EventBus::on('messages.provider.react', [MessagesSimProvider::class, 'onReact']);
EventBus::on('messages.provider.find', [MessagesSimProvider::class, 'onFind']);
EventBus::on('messages.provider.open', [MessagesSimProvider::class, 'onOpen']);
