<?php
declare(strict_types=1);

/** Advisor provider: mail reports SMTP readiness and a failing queue. */
final class MailAdvisor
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
            error_log('[mail advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }

    /** @return list<array<string,mixed>> */
    private static function items(): array
    {
        if (!MailAccountsRepository::hasAnySmtp()) {
            return [[
                'id' => 'mail.not_configured',
                'owner' => 'mail',
                'severity' => 'warn',
                'title' => t('mail.advisor.not_configured.title'),
                'detail' => t('mail.advisor.not_configured.detail'),
                'why' => t('mail.advisor.not_configured.why'),
                'risk' => t('mail.advisor.not_configured.risk'),
                'href' => '/mail/settings',
            ]];
        }
        $out = [[
            'id' => 'mail.configured',
            'owner' => 'mail',
            'severity' => 'ok',
            'title' => t('mail.advisor.configured.title'),
            'href' => '/mail/settings',
        ]];
        if (MailSendsRepository::tableReady()) {
            $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_mail_sends WHERE STATUS = ? AND DTSEND > ?');
            $st->execute([MailSendsRepository::STATUS_ERROR, time() - 7 * 86400]);
            $n = (int)$st->fetchColumn();
            if ($n > 0) {
                $out[] = [
                    'id' => 'mail.failed_queue',
                    'owner' => 'mail',
                    'severity' => 'warn',
                    'title' => t('mail.advisor.failed.title', ['n' => (string)$n]),
                    'detail' => t('mail.advisor.failed.detail'),
                    'why' => t('mail.advisor.failed.why'),
                    'risk' => t('mail.advisor.failed.risk'),
                    'href' => '/mail/sends',
                ];
            }
        }
        return $out;
    }
}
