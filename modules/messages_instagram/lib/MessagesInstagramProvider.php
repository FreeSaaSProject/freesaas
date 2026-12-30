<?php
declare(strict_types=1);

final class MessagesInstagramProvider extends MessagesEdgeBridge
{
    public const SERVICE = 'messages_instagram';
    public const PROVIDER = 'instagram';
    public const MODULE = 'messages_instagram';
    public const LABEL_KEY = 'messages_instagram.module.name';

    public static function register(): void
    {
        self::registerProvider();
    }

    public static function edgeHtml(): string
    {
        return self::edgeHostsSectionHtml('messages_instagram.edge.title', 'messages_instagram.edge.hint');
    }
}
