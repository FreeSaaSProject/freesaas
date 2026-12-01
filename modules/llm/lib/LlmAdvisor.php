<?php
declare(strict_types=1);

/** Advisor provider: LLM profile + agent (MCP/OAuth) connections report their own state. */
final class LlmAdvisor
{
    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function collect($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        try {
            foreach (self::items() as $it) {
                $items[] = $it;
            }
        } catch (Throwable $e) {
            error_log('[llm advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }

    /** @return list<array<string,mixed>> */
    private static function items(): array
    {
        $out = [];
        if (!LlmConfig::hasReadyProfile()) {
            $out[] = [
                'id' => 'llm.no_profile',
                'owner' => 'llm',
                'severity' => 'warn',
                'title' => t('llm.advisor.no_profile.title'),
                'detail' => t('llm.advisor.no_profile.detail'),
                'why' => t('llm.advisor.no_profile.why'),
                'risk' => t('llm.advisor.no_profile.risk'),
                'href' => '/llm/tokens',
            ];
        } else {
            $out[] = [
                'id' => 'llm.profile_ok',
                'owner' => 'llm',
                'severity' => 'ok',
                'title' => t('llm.advisor.profile_ok.title'),
                'href' => '/llm/tokens',
            ];
        }

        if (OAuthTokensRepository::tokensReady()) {
            if (OAuthTokensRepository::listActiveConnections() === []) {
                $out[] = [
                    'id' => 'llm.no_agent_connections',
                    'owner' => 'llm',
                    'severity' => 'warn',
                    'title' => t('llm.advisor.no_agents.title'),
                    'detail' => t('llm.advisor.no_agents.detail', ['url' => OAuthServer::mcpUrl()]),
                    'why' => t('llm.advisor.no_agents.why'),
                    'risk' => t('llm.advisor.no_agents.risk'),
                    'href' => '/llm/oauth',
                ];
            } else {
                $out[] = [
                    'id' => 'llm.agents_ok',
                    'owner' => 'llm',
                    'severity' => 'ok',
                    'title' => t('llm.advisor.agents_ok.title'),
                    'href' => '/llm/oauth',
                ];
            }
        }
        return $out;
    }
}
