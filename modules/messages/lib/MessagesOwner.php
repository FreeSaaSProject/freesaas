<?php
declare(strict_types=1);

/**
 * Strict owner scope for the personal message hub.
 * SUPERADMIN_ACCESS does not open another person's chats.
 */
final class MessagesOwner
{
    public static function userId(): int
    {
        $id = Auth::userId();
        if ($id < 1) {
            throw new RuntimeException(t('messages.err.auth'));
        }
        return $id;
    }

    public static function canUse(): bool
    {
        return Auth::check() && Auth::can('messages.view');
    }

    /**
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>
     */
    public static function requireOwned(?array $row): array
    {
        if ($row === null) {
            throw new InvalidArgumentException(t('messages.err.not_found'));
        }
        $owner = (int)($row['USER_ID'] ?? $row['user_id'] ?? 0);
        if ($owner !== self::userId()) {
            throw new RuntimeException(t('messages.err.forbidden'));
        }
        return $row;
    }

    public static function externalBearer(): bool
    {
        return class_exists('BearerAuth', false) && BearerAuth::hasBearerHeader();
    }

    public const PREF_AGENT_SEND = 'messages.agent_send';

    public static function agentSendAllowed(): bool
    {
        if (!class_exists('UserPrefsRepository', false)) {
            return false;
        }
        return UserPrefsRepository::get(self::userId(), self::PREF_AGENT_SEND) === '1';
    }

    public static function setAgentSend(bool $on): void
    {
        if (!class_exists('UserPrefsRepository', false)) {
            throw new RuntimeException(t('messages.err.forbidden'));
        }
        UserPrefsRepository::set(self::userId(), self::PREF_AGENT_SEND, $on ? '1' : '0');
    }

    /** External MCP may send only after the owner turns the mode on. The in-app assistant still confirms. */
    public static function assertAgentMaySend(): void
    {
        if (self::externalBearer() && !self::agentSendAllowed()) {
            throw new RuntimeException(t('messages.err.mcp_confirm'));
        }
    }
}
