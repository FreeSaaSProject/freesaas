<?php
declare(strict_types=1);

/** Advisor provider: assistant reports its own readiness (LLM profile, staff bot link). */
final class AssistantAdvisor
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
            error_log('[assistant advisor] ' . $e->getMessage());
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
                'id' => 'assistant.no_llm',
                'owner' => 'assistant',
                'severity' => 'warn',
                'title' => t('assistant.advisor.no_llm.title'),
                'detail' => t('assistant.advisor.no_llm.detail'),
                'why' => t('assistant.advisor.no_llm.why'),
                'risk' => t('assistant.advisor.no_llm.risk'),
                'href' => '/llm/tokens',
            ];
            return $out;
        }

        // Per-user nudge: the staff bot is configured but this person did not link their chat yet.
        $uid = Auth::check() ? (int)Auth::userId() : 0;
        if (
            $uid > 0
            && ModuleManager::isEnabled('bots')
            && class_exists('BotsConfig', false)
            && BotsConfig::anyTokenConfigured()
            && class_exists('BotLinksRepository', false)
            && BotLinksRepository::tableReady()
        ) {
            $link = BotLinksRepository::find(BotLinksRepository::SOURCE_STAFF, $uid);
            if ($link === null || ($link['telegram_chat_id'] === '' && $link['max_user_id'] === '')) {
                $out[] = [
                    'id' => 'assistant.bot_not_linked:' . $uid,
                    'owner' => 'assistant',
                    'severity' => 'info',
                    'title' => t('assistant.advisor.bot_not_linked.title'),
                    'detail' => t('assistant.advisor.bot_not_linked.detail'),
                    'why' => t('assistant.advisor.bot_not_linked.why'),
                    'risk' => t('assistant.advisor.bot_not_linked.risk'),
                    'href' => '/users/' . $uid,
                ];
            }
        }
        return $out;
    }
}
