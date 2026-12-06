<?php
declare(strict_types=1);

/**
 * RM-14: route 1C Client-Bank .txt attachments from IMAP into BankSyncService.
 *
 * Optional allowlist: cfg banks.mail_1c_from_allow (comma emails / *@domain).
 * Empty allowlist = accept any From (still requires a file link for 1c_client_bank).
 * Optional banks.mail_1c_account_id forces a ledger account when linked.
 */
final class Banks1cMailInbound
{
    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function onInboundRoute($payload)
    {
        if (!is_array($payload) || !empty($payload['handled'])) {
            return $payload;
        }
        if (!class_exists('BankSyncService', false) || !class_exists('Bank1cParser', false)) {
            return $payload;
        }
        $from = strtolower(trim((string)($payload['from'] ?? '')));
        if (!self::fromAllowed($from)) {
            return $payload;
        }
        $attachments = is_array($payload['attachments'] ?? null) ? $payload['attachments'] : [];
        $imported = [];
        foreach ($attachments as $att) {
            if (!is_array($att)) {
                continue;
            }
            $filename = (string)($att['filename'] ?? '');
            $content = (string)($att['content'] ?? '');
            if ($content === '') {
                continue;
            }
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if ($ext !== '' && $ext !== 'txt') {
                continue;
            }
            if (!Bank1cParser::sniff($content)) {
                continue;
            }
            $accountId = self::resolveAccountId($content);
            if ($accountId < 1) {
                continue;
            }
            try {
                $stats = BankSyncService::importStatementFile($accountId, $content, $filename);
                $imported[] = [
                    'account_id' => $accountId,
                    'filename' => $filename,
                    'stats' => $stats,
                ];
            } catch (Throwable $e) {
                error_log('[banks_1c_file] mail inbound import: ' . $e->getMessage());
                $imported[] = [
                    'account_id' => $accountId,
                    'filename' => $filename,
                    'error' => $e->getMessage(),
                ];
            }
        }
        if ($imported === []) {
            return $payload;
        }
        $payload['handled'] = true;
        $payload['purpose'] = 'bank_statement';
        $payload['result'] = [
            'provider' => '1c_client_bank',
            'source' => 'mail',
            'imports' => $imported,
        ];
        if ((int)($payload['message_id'] ?? 0) > 0) {
            self::tagMessageMeta((int)$payload['message_id'], $payload['result']);
        }
        return $payload;
    }

    private static function fromAllowed(string $from): bool
    {
        $raw = '';
        if (class_exists('BanksConfig', false)) {
            $raw = trim((string)BanksConfig::get('mail_1c_from_allow', ''));
        }
        if ($raw === '') {
            return true;
        }
        if ($from === '') {
            return false;
        }
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $pat) {
            $pat = strtolower(trim($pat));
            if ($pat === '') {
                continue;
            }
            if ($pat === $from) {
                return true;
            }
            if (str_starts_with($pat, '*@')) {
                $domain = substr($pat, 1);
                if ($domain !== '' && str_ends_with($from, $domain)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function resolveAccountId(string $content): int
    {
        if (!class_exists('BankAccountLinksRepository', false)) {
            return 0;
        }
        $forced = 0;
        if (class_exists('BanksConfig', false)) {
            $forced = max(0, (int)BanksConfig::get('mail_1c_account_id', 0));
        }
        if ($forced > 0) {
            $link = BankAccountLinksRepository::fileLinkForLedgerAccount($forced, '1c_client_bank');
            if ($link !== null) {
                return $forced;
            }
        }
        $parsed = Bank1cParser::parse($content);
        $acctNum = preg_replace('/\D+/', '', (string)($parsed['account_number'] ?? '')) ?? '';
        $links = [];
        foreach (BankAccountLinksRepository::listFileLinks() as $link) {
            if (!is_array($link)) {
                continue;
            }
            if ((string)($link['provider'] ?? '') !== '1c_client_bank') {
                continue;
            }
            $links[] = $link;
        }
        if ($acctNum !== '') {
            foreach ($links as $link) {
                $num = preg_replace('/\D+/', '', (string)($link['account_number'] ?? '')) ?? '';
                if ($num !== '' && $num === $acctNum) {
                    return (int)($link['account_id'] ?? 0);
                }
            }
        }
        if (count($links) === 1) {
            return (int)($links[0]['account_id'] ?? 0);
        }
        return 0;
    }

    /** @param array<string,mixed> $result */
    private static function tagMessageMeta(int $messageId, array $result): void
    {
        if (!class_exists('MailMessagesRepository', false) || !MailMessagesRepository::tableReady()) {
            return;
        }
        try {
            $row = MailMessagesRepository::find($messageId);
            if ($row === null || !Database::columnExists('base_mail_messages', 'META_JSON')) {
                return;
            }
            $meta = [];
            $raw = (string)($row['META_JSON'] ?? '');
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $meta = $decoded;
                }
            }
            $meta['inbound_route'] = [
                'purpose' => 'bank_statement',
                'at' => time(),
                'result' => $result,
            ];
            $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            Database::pdo()->prepare('UPDATE base_mail_messages SET META_JSON = ? WHERE ID = ?')
                ->execute([$json, $messageId]);
        } catch (Throwable $e) {
            error_log('[banks_1c_file] tag message meta: ' . $e->getMessage());
        }
    }
}
