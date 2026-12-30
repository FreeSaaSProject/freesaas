<?php
declare(strict_types=1);

final class MessagesWhatsappProvider extends MessagesEdgeBridge
{
    public const SERVICE = 'messages_whatsapp';
    public const PROVIDER = 'whatsapp';
    public const MODULE = 'messages_whatsapp';
    public const LABEL_KEY = 'messages_whatsapp.module.name';

    public static function register(): void
    {
        self::registerProvider();
    }

    public static function edgeHtml(): string
    {
        return self::edgeHostsSectionHtml('messages_whatsapp.edge.title', 'messages_whatsapp.edge.hint');
    }
}
