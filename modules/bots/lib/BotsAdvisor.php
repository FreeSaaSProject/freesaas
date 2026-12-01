<?php
declare(strict_types=1);

/** Advisor provider: bots reports missing tokens and a failing send queue. */
final class BotsAdvisor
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
            error_log('[bots advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }

    /** @return list<array<string,mixed>> */
    private static function items(): array
    {
        if (!BotsConfig::anyTokenConfigured()) {
            return [[
                'id' => 'bots.no_token',
                'owner' => 'bots',
                'severity' => 'warn',
                'title' => t('bots.advisor.no_token.title'),
                'detail' => t('bots.advisor.no_token.detail'),
                'why' => t('bots.advisor.no_token.why'),
                'risk' => t('bots.advisor.no_token.risk'),
                'href' => '/bots/settings',
            ]];
        }
        $out = [[
            'id' => 'bots.token_ok',
            'owner' => 'bots',
            'severity' => 'ok',
            'title' => t('bots.advisor.token_ok.title'),
            'href' => '/bots/settings',
        ]];
        if (BotSendsRepository::tableReady()) {
            $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_telegram_sends WHERE STATUS = ? AND DTSEND > ?');
            $st->execute([BotSendsRepository::STATUS_ERROR, time() - 7 * 86400]);
            $n = (int)$st->fetchColumn();
            if ($n > 0) {
                $out[] = [
                    'id' => 'bots.failed_queue',
                    'owner' => 'bots',
                    'severity' => 'warn',
                    'title' => t('bots.advisor.failed.title', ['n' => (string)$n]),
                    'detail' => t('bots.advisor.failed.detail'),
                    'why' => t('bots.advisor.failed.why'),
                    'risk' => t('bots.advisor.failed.risk'),
                    'href' => '/bots/sends',
                ];
            }
        }
        return $out;
    }
}
