<?php
declare(strict_types=1);

/**
 * Detect DSN/bounce inbound messages, link to original send, mark permanent failures.
 */
final class MailBounce
{
    /** @var list<string> */
    private const DAEMON_FROM = [
        'mailer-daemon@',
        'postmaster@',
        'mail-daemon@',
        'noreply@',
    ];

    /**
     * @param array<string,mixed> $msg IMAP-parsed or stored message fields
     */
    public static function looksLikeBounce(array $msg): bool
    {
        $from = strtolower(trim((string)($msg['from_addr'] ?? '')));
        $subject = strtolower(trim((string)($msg['subject'] ?? '')));
        $body = strtolower((string)($msg['body_text'] ?? '') . "\n" . (string)($msg['body_html'] ?? ''));
        $ctype = strtolower((string)(($msg['meta']['content_type'] ?? '') ?: ''));

        foreach (self::DAEMON_FROM as $prefix) {
            if (str_starts_with($from, $prefix) || str_contains($from, $prefix)) {
                return true;
            }
        }
        if (str_contains($ctype, 'multipart/report') || str_contains($ctype, 'delivery-status')) {
            return true;
        }
        $subjHints = [
            'delivery status notification',
            'undelivered mail',
            'undeliverable',
            'mail delivery failed',
            'delivery failure',
            'returned mail',
            'failure notice',
            'delivery has failed',
            'не доставлено',
            'недоставлен',
        ];
        foreach ($subjHints as $h) {
            if (str_contains($subject, $h)) {
                return true;
            }
        }
        if (str_contains($body, 'diagnostic-code:')
            || str_contains($body, 'action: failed')
            || str_contains($body, 'status: 5.')
            || str_contains($body, 'mx records point to non-existent')
        ) {
            return true;
        }
        return false;
    }

    public static function isPermanentFailure(string $text): bool
    {
        $t = strtolower($text);
        if (preg_match('/\b5\.\d\.\d\b/', $t)) {
            return true;
        }
        $hints = [
            'permanent failure',
            'user unknown',
            'mailbox unavailable',
            'does not exist',
            'non-existent hosts',
            'no such user',
            'recipient rejected',
            'invalid recipient',
            'address rejected',
            'domain not found',
            'nxdomain',
            'host not found',
        ];
        foreach ($hints as $h) {
            if (str_contains($t, $h)) {
                return true;
            }
        }
        return false;
    }

    public static function isTransientFailure(string $text): bool
    {
        $t = strtolower($text);
        if (preg_match('/\b4\.\d\.\d\b/', $t)) {
            return true;
        }
        $hints = ['temporary', 'try again', 'greylist', 'deferred', 'mailbox full', 'over quota'];
        foreach ($hints as $h) {
            if (str_contains($t, $h)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Process a newly stored inbound message if it is a bounce.
     *
     * @param array<string,mixed> $msg fields: from_addr, subject, body_text, body_html, meta, …
     * @return array{
     *   is_bounce:bool,handled:bool,send_id:int,permanent:bool,addr:string,
     *   reason:string,wake:bool
     * }
     */
    public static function handleInbound(int $messageId, array $msg, int $employeeId = 0): array
    {
        $out = [
            'is_bounce' => false,
            'handled' => false,
            'send_id' => 0,
            'permanent' => false,
            'addr' => '',
            'reason' => '',
            'wake' => false,
        ];
        if (!self::looksLikeBounce($msg)) {
            return $out;
        }
        $out['is_bounce'] = true;
        $blob = (string)($msg['body_text'] ?? '') . "\n" . (string)($msg['body_html'] ?? '')
            . "\n" . (string)($msg['subject'] ?? '');
        $meta = is_array($msg['meta'] ?? null) ? $msg['meta'] : [];
        $origMsgId = self::extractOriginalMessageId($blob, $meta);
        $failedAddr = self::extractFailedAddress($blob, $meta);
        $send = self::findOriginalSend($origMsgId, $failedAddr);
        $permanent = self::isPermanentFailure($blob);
        $transient = !$permanent && self::isTransientFailure($blob);
        if (!$permanent && !$transient) {
            // Unknown DSN class — treat as permanent when MX/non-existent language present.
            $permanent = self::isPermanentFailure($blob) || str_contains(strtolower($blob), 'non-existent');
        }
        $out['permanent'] = $permanent;
        $reason = self::shortReason($blob);
        $out['reason'] = $reason;

        if ($send !== null) {
            $sendId = (int)$send['ID'];
            $out['send_id'] = $sendId;
            $addr = $failedAddr !== '' ? $failedAddr : (string)$send['TO_ADDR'];
            $out['addr'] = $addr;
            MailSendsRepository::markBounced($sendId, $reason, $origMsgId, $permanent);
            if ($permanent && $addr !== '') {
                MailInvalid::mark($addr, MailInvalid::REASON_BOUNCE, $sendId, $reason, $messageId);
            }
            MailCrmBridge::logBounce($send, $reason, $messageId);
            $out['handled'] = true;
            $out['wake'] = true;
            EventBus::emit('mail.bounce', [
                'message_id' => $messageId,
                'send_id' => $sendId,
                'employee_id' => $employeeId > 0
                    ? $employeeId
                    : (int)(($send['META_JSON'] ? (json_decode((string)$send['META_JSON'], true)['employee_id'] ?? 0) : 0)),
                'to' => $addr,
                'subject' => (string)($send['SUBJECT'] ?? ''),
                'permanent' => $permanent,
                'reason' => $reason,
                'original_message_id' => $origMsgId,
                'crm' => MailCrmBridge::crmContextFromSendRow($send),
            ]);
            return $out;
        }

        // Unmatched bounce: still block failed address when permanent + address found.
        if ($permanent && $failedAddr !== '') {
            $out['addr'] = $failedAddr;
            MailInvalid::mark($failedAddr, MailInvalid::REASON_BOUNCE, 0, $reason, $messageId);
            $out['handled'] = true;
            $out['wake'] = $employeeId > 0;
            if ($out['wake']) {
                EventBus::emit('mail.bounce', [
                    'message_id' => $messageId,
                    'send_id' => 0,
                    'employee_id' => $employeeId,
                    'to' => $failedAddr,
                    'subject' => (string)($msg['subject'] ?? ''),
                    'permanent' => true,
                    'reason' => $reason,
                    'original_message_id' => $origMsgId,
                    'crm' => ['company_id' => 0, 'deal_id' => 0, 'client_id' => 0],
                ]);
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $meta
     */
    private static function extractOriginalMessageId(string $blob, array $meta): string
    {
        foreach (['in_reply_to', 'in-reply-to', 'references'] as $k) {
            $v = trim((string)($meta[$k] ?? ''));
            if ($v !== '') {
                if (preg_match('/<([^>]+)>/', $v, $m)) {
                    return trim($m[1]);
                }
                return trim($v, " \t<>");
            }
        }
        if (preg_match('/Message-ID:\s*<?([^\s>]+)>?/i', $blob, $m)) {
            // Prefer Original-Message-ID / In-Reply-To when present.
        }
        if (preg_match('/Original-Message-ID:\s*<?([^\s>]+)>?/i', $blob, $m)) {
            return trim($m[1], " \t<>");
        }
        if (preg_match('/In-Reply-To:\s*<?([^\s>]+)>?/i', $blob, $m)) {
            return trim($m[1], " \t<>");
        }
        // Our outbound Message-IDs often appear quoted in DSN body.
        if (preg_match('/<([A-Za-z0-9._%+\-=]+@[A-Za-z0-9.\-]+)>/', $blob, $m)) {
            $cand = $m[1];
            // Skip the bounce's own Message-ID when from mailer-daemon domains if possible.
            return $cand;
        }
        return '';
    }

    /**
     * @param array<string,mixed> $meta
     */
    private static function extractFailedAddress(string $blob, array $meta): string
    {
        $final = trim((string)($meta['final_recipient'] ?? ''));
        if ($final !== '') {
            return SmtpClient::cleanAddr($final);
        }
        if (preg_match('/Final-Recipient:\s*(?:rfc822;\s*)?([^\s\r\n]+)/i', $blob, $m)) {
            return SmtpClient::cleanAddr($m[1]);
        }
        if (preg_match('/Original-Recipient:\s*(?:rfc822;\s*)?([^\s\r\n]+)/i', $blob, $m)) {
            return SmtpClient::cleanAddr($m[1]);
        }
        if (preg_match('/(?:failed|undeliverable|recipient)[^<\n]{0,40}<([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})>/i', $blob, $m)) {
            return SmtpClient::cleanAddr($m[1]);
        }
        return '';
    }

    /** @return array<string,mixed>|null */
    private static function findOriginalSend(string $messageId, string $failedAddr): ?array
    {
        if (!MailSendsRepository::tableReady()) {
            return null;
        }
        $mid = trim($messageId, " \t<>");
        if ($mid !== '' && Database::columnExists('base_mail_sends', 'MESSAGE_ID')) {
            $st = Database::pdo()->prepare(
                'SELECT * FROM base_mail_sends WHERE MESSAGE_ID = ? OR MESSAGE_ID = ? ORDER BY ID DESC LIMIT 1'
            );
            $st->execute([$mid, '<' . $mid . '>']);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
            // STATUS_DESCR historically embeds "sent <id@host>"
            $st = Database::pdo()->prepare(
                'SELECT * FROM base_mail_sends WHERE STATUS_DESCR LIKE ? ORDER BY ID DESC LIMIT 5'
            );
            $st->execute(['%' . $mid . '%']);
            $cand = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($cand)) {
                return $cand;
            }
        }
        $addr = SmtpClient::cleanAddr($failedAddr);
        if ($addr !== '') {
            $st = Database::pdo()->prepare(
                'SELECT * FROM base_mail_sends WHERE TO_ADDR = ? AND STATUS IN (?,?) ORDER BY ID DESC LIMIT 1'
            );
            $st->execute([
                $addr,
                MailSendsRepository::STATUS_SENT,
                MailSendsRepository::STATUS_BOUNCED,
            ]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }
        return null;
    }

    private static function shortReason(string $blob): string
    {
        $lines = preg_split('/\r\n|\n|\r/', $blob) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $l = strtolower($line);
            if (str_contains($l, 'diagnostic-code')
                || str_contains($l, 'non-existent')
                || str_contains($l, 'user unknown')
                || str_contains($l, 'status: 5.')
                || str_contains($l, 'mailbox unavailable')
            ) {
                return mb_substr($line, 0, 255);
            }
        }
        return mb_substr(trim(preg_replace('/\s+/', ' ', $blob) ?? ''), 0, 255);
    }
}
