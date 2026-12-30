<?php
declare(strict_types=1);

final class MessagesTelegramProvider extends MessagesEdgeBridge
{
    public const SERVICE = 'messages_telegram';
    public const PROVIDER = 'telegram';
    public const MODULE = 'messages_telegram';
    public const LABEL_KEY = 'messages_telegram.module.name';

    public static function register(): void
    {
        self::registerProvider();
    }

    public static function edgeHtml(): string
    {
        return self::edgeHostsSectionHtml('messages_telegram.edge.title', 'messages_telegram.edge.hint');
    }
}
