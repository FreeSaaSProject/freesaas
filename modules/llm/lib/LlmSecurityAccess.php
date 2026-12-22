<?php
declare(strict_types=1);

/**
 * Answer to EventBus `security.access.collect` (owner: module `security`): which external agents are connected
 * through OAuth/MCP. Metadata only — client, staff member, scope, dates; never token values or hashes.
 */
final class LlmSecurityAccess
{
    private const LIMIT = 100;

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function onCollect($payload)
    {
        if (!is_array($payload) || !is_array($payload['sections'] ?? null) || !OAuthTokensRepository::tokensReady()) {
            return $payload;
        }
        $conns = OAuthTokensRepository::listActiveConnections();
        $names = UsersRepository::staffNamesIncluding(array_column($conns, 'user_id'));
        $fmt = static fn (int $ts): string => $ts > 0 ? date('Y-m-d H:i', $ts) : '—';
        $rows = [];
        foreach (array_slice($conns, 0, self::LIMIT) as $c) {
            $rows[] = [
                $c['client_name'] !== '' ? $c['client_name'] : $c['client_id'],
                $names[$c['user_id']] ?? ('#' . $c['user_id']),
                $c['scope'],
                $fmt($c['created_at']),
                $fmt($c['refresh_expires_at']),
            ];
        }
        $payload['sections'][] = [
            'id' => 'llm.oauth',
            'owner' => 'llm',
            'title' => t('llm.security_access.title', ['n' => (string)count($conns)]),
            'columns' => [t('llm.security_access.col.client'), t('llm.security_access.col.user'), t('llm.security_access.col.scope'), t('llm.security_access.col.created'), t('llm.security_access.col.expires')],
            'rows' => $rows,
            'note' => t('llm.security_access.note', ['agents' => trim((string)Config::get('llm', 'oauth_agents_allowed', '*')) ?: '*']),
        ];

        return $payload;
    }
}
