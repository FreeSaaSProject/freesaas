<?php
declare(strict_types=1);

/**
 * Public enqueue helper + EventBus listener for mail.send.
 *
 * Payload keys: to (or email), to_name, subject, text, html, from, reply_to,
 * dedupe_key, client_id, id_operator, dtsend, meta.
 * Listener sets: queued_id, handled, error.
 */
final class MailSend
{
    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onSend($payload): array
    {
        if (!is_array($payload)) {
            return ['handled' => false, 'error' => 'invalid payload'];
        }
        if (!empty($payload['handled']) && (int)($payload['queued_id'] ?? 0) > 0) {
            return $payload;
        }
        if (class_exists(AiEmpQaContext::class, false) && AiEmpQaContext::blocksSideEffects()) {
            return self::qaDryRunPayload($payload);
        }
        try {
            $id = MailSendsRepository::enqueue(self::normalize($payload));
            $payload['queued_id'] = $id;
            $payload['handled'] = true;
            $payload['error'] = '';
        } catch (Throwable $e) {
            $payload['handled'] = false;
            $payload['error'] = $e->getMessage();
            $payload['queued_id'] = 0;
        }
        return $payload;
    }

    /**
     * Convenience for domain modules (goes through mail.send so other listeners can intercept).
     *
     * @param array<string,mixed> $opts
     */
    public static function enqueue(array $opts): int
    {
        if (class_exists(AiEmpQaContext::class, false) && AiEmpQaContext::blocksSideEffects()) {
            self::qaDryRunPayload($opts);
            return 0;
        }
        $res = EventBus::emit('mail.send', $opts);
        if (is_array($res) && (int)($res['queued_id'] ?? 0) > 0) {
            return (int)$res['queued_id'];
        }
        return MailSendsRepository::enqueue(self::normalize($opts));
    }

    /**
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    private static function qaDryRunPayload(array $opts): array
    {
        $norm = self::normalize($opts);
        AiEmpQaContext::noteBlocked('mail_send');
        $result = [
            'ok' => true,
            'dry_run' => true,
            'qa' => true,
            'queued_id' => 0,
            'to' => (string)($norm['to'] ?? ''),
            'subject' => (string)($norm['subject'] ?? ''),
            'message' => 'qa_mail_simulated',
        ];
        AiEmpQaContext::noteDryRun('mail_send', $result);
        $opts['queued_id'] = 0;
        $opts['handled'] = true;
        $opts['dry_run'] = true;
        $opts['qa'] = true;
        $opts['error'] = '';
        return $opts;
    }

    /**
     * Synchronous test message: enqueue, send immediately, report the outcome.
     *
     * @return array{ok:bool,id:int,error:string,message_id:string}
     */
    /**
     * Synchronous test via a mailbox SMTP.
     *
     * @return array{ok:bool,id:int,error:string,message_id:string}
     */
    public static function sendTest(string $to, string $subject = '', string $text = '', int $accountId = 0): array
    {
        $subject = trim($subject) !== '' ? $subject : t('mail.test.default_subject');
        $text = trim($text) !== '' ? $text : t('mail.test.default_text') . ' ' . date('Y-m-d H:i:s');
        $acc = null;
        if ($accountId > 0) {
            $acc = MailAccountsRepository::find($accountId);
        }
        if ($acc === null) {
            $acc = MailAccountsRepository::findDefaultOutbound();
            $accountId = $acc !== null ? (int)$acc['ID'] : 0;
        }
        if ($acc === null) {
            return ['ok' => false, 'id' => 0, 'error' => t('mail.err.not_configured'), 'message_id' => ''];
        }
        $transport = MailAccountsRepository::resolveSmtp($acc);
        if (empty($transport['configured'])) {
            return ['ok' => false, 'id' => 0, 'error' => t('mail.err.not_configured'), 'message_id' => ''];
        }
        try {
            $id = MailSendsRepository::enqueue([
                'to' => $to,
                'subject' => $subject,
                'text' => $text,
                'from' => (string)$transport['from_default'],
                'reply_to' => (string)$transport['reply_to_default'],
                'account_id' => $accountId,
                'id_operator' => self::operatorId(),
                'meta' => ['source' => 'test', 'account_id' => $accountId],
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'id' => 0, 'error' => $e->getMessage(), 'message_id' => ''];
        }
        $r = MailDrain::runOne($id);
        $ok = ($r['status'] ?? '') === 'sent';
        return [
            'ok' => $ok,
            'id' => $id,
            'error' => $ok ? '' : (string)($r['reason'] ?? ''),
            'message_id' => (string)($r['message_id'] ?? ''),
        ];
    }

    /**
     * @param array<string,mixed> $p
     * @return array<string,mixed>
     */
    private static function normalize(array $p): array
    {
        $to = (string)($p['to'] ?? '');
        if ($to === '') {
            $to = (string)($p['email'] ?? '');
        }
        return [
            'to' => $to,
            'to_name' => (string)($p['to_name'] ?? $p['name'] ?? ''),
            'subject' => (string)($p['subject'] ?? ''),
            'text' => (string)($p['text'] ?? ''),
            'html' => (string)($p['html'] ?? ''),
            'from' => (string)($p['from'] ?? ''),
            'reply_to' => (string)($p['reply_to'] ?? ''),
            'dedupe_key' => (string)($p['dedupe_key'] ?? ''),
            'client_id' => (int)($p['client_id'] ?? 0),
            'account_id' => max(0, (int)($p['account_id'] ?? 0)),
            'dtsend' => (int)($p['dtsend'] ?? 0),
            'id_operator' => (int)($p['id_operator'] ?? self::operatorId()),
            'meta' => is_array($p['meta'] ?? null) ? $p['meta'] : null,
        ];
    }

    private static function operatorId(): int
    {
        return class_exists('Auth', false) ? (int)Auth::userId() : 0;
    }
}
