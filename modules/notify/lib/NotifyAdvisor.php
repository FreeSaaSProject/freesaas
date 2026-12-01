<?php
declare(strict_types=1);

/** Advisor provider: notify reports whether any delivery channel exists and whether rules are defined. */
final class NotifyAdvisor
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
            error_log('[notify advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }

    /** @return list<array<string,mixed>> */
    private static function items(): array
    {
        $out = [];
        $botOk = ModuleManager::isEnabled('bots') && class_exists('BotsConfig', false) && BotsConfig::anyTokenConfigured();
        $mailOk = ModuleManager::isEnabled('mail') && class_exists('MailConfig', false) && MailConfig::isConfigured();
        if (!$botOk && !$mailOk) {
            $out[] = [
                'id' => 'notify.no_channel',
                'owner' => 'notify',
                'severity' => 'warn',
                'title' => t('notify.advisor.no_channel.title'),
                'detail' => t('notify.advisor.no_channel.detail'),
                'why' => t('notify.advisor.no_channel.why'),
                'risk' => t('notify.advisor.no_channel.risk'),
                'href' => '/notify/rules',
            ];
        }
        if (NotifyRulesRepository::tableReady() && NotifyRulesRepository::listAll() === []) {
            $out[] = [
                'id' => 'notify.no_rules',
                'owner' => 'notify',
                'severity' => 'info',
                'title' => t('notify.advisor.no_rules.title'),
                'detail' => t('notify.advisor.no_rules.detail'),
                'why' => t('notify.advisor.no_rules.why'),
                'risk' => t('notify.advisor.no_rules.risk'),
                'href' => '/notify/rules',
            ];
        }
        return $out;
    }
}
