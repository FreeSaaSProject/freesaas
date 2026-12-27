<?php
declare(strict_types=1);

/**
 * Corporate email challenge: send a short code, elevate trust_tier when the client pastes it.
 */
final class ClientEmailVerification
{
    public const TTL_SECONDS = 3600;
    public const MAX_ATTEMPTS = 5;
    public const CODE_LEN = 6;

    /** @var list<string> */
    private const FREEMAIL = [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.uk', 'yandex.ru', 'yandex.com',
        'ya.ru', 'mail.ru', 'inbox.ru', 'bk.ru', 'list.ru', 'internet.ru', 'outlook.com',
        'hotmail.com', 'live.com', 'icloud.com', 'me.com', 'mail.com', 'proton.me',
        'protonmail.com', 'gmx.com', 'gmx.de', 'aol.com', 'rambler.ru',
    ];

    public static function tableReady(): bool
    {
        return Database::tableExists('base_client_verifications');
    }

    public static function isFreemail(string $domain): bool
    {
        $domain = strtolower(trim($domain));
        return $domain !== '' && in_array($domain, self::FREEMAIL, true);
    }

    public static function domainOf(string $email): string
    {
        $email = class_exists('ClientIdentity', false)
            ? ClientIdentity::normalizeEmail($email)
            : strtolower(trim($email));
        if ($email === '' || strpos($email, '@') === false) {
            return '';
        }
        return substr($email, (int)strrpos($email, '@') + 1);
    }

    /**
     * @return array{ok:bool,error?:string,verification_id?:int,email?:string,domain?:string,expires_at?:int}
     */
    public static function send(int $clientId, string $emailRaw): array
    {
        if ($clientId < 1 || !self::tableReady()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }
        $email = class_exists('ClientIdentity', false)
            ? ClientIdentity::normalizeEmail($emailRaw)
            : strtolower(trim($emailRaw));
        if ($email === '') {
            return ['ok' => false, 'error' => t('clients.verify.err.email')];
        }
        $domain = self::domainOf($email);
        if ($domain === '' || self::isFreemail($domain)) {
            return ['ok' => false, 'error' => t('clients.verify.err.freemail')];
        }
        if (class_exists(AiEmpQaContext::class, false) && AiEmpQaContext::blocksSideEffects()) {
            // QA: no SMTP, no verification row, no client mail patch. Code → manager secret only.
            $code = self::generateCode();
            $expires = time() + self::TTL_SECONDS;
            AiEmpQaContext::setSecret('email_verify_code', $code);
            AiEmpQaContext::setSecret('email_verify_email', $email);
            AiEmpQaContext::noteBlocked('email_verify_send');
            $payload = [
                'ok' => true,
                'dry_run' => true,
                'qa' => true,
                'verification_id' => 0,
                'email' => $email,
                'domain' => $domain,
                'expires_at' => $expires,
                'message' => 'qa_verify_sent',
            ];
            AiEmpQaContext::noteDryRun('email_verify_send', $payload);
            return $payload;
        }
        // Rate: one active pending per client; resend allowed after prior expires or 60s.
        $pending = self::findPending($clientId);
        if ($pending !== null) {
            $created = (int)($pending['created_at'] ?? 0);
            if ($created > 0 && (time() - $created) < 60) {
                return ['ok' => false, 'error' => t('clients.verify.err.rate')];
            }
        }

        $code = self::generateCode();
        $hash = hash('sha256', $code);
        $now = time();
        $expires = $now + self::TTL_SECONDS;
        $pdo = Database::pdo();
        // Invalidate previous unused codes.
        $pdo->prepare(
            'UPDATE base_client_verifications SET verified_at = ? WHERE client_id = ? AND verified_at = 0'
        )->execute([$now, $clientId]);
        $pdo->prepare(
            'INSERT INTO base_client_verifications
             (client_id, email, domain, code_hash, attempts, expires_at, verified_at, created_at)
             VALUES (?,?,?,?,0,?,0,?)'
        )->execute([$clientId, $email, $domain, $hash, $expires, $now]);
        $vid = (int)$pdo->lastInsertId();

        if (!class_exists('MailSend', false)) {
            return ['ok' => false, 'error' => t('clients.verify.err.mail')];
        }
        $subject = t('clients.verify.mail_subject');
        $body = t('clients.verify.mail_body', ['code' => $code, 'domain' => $domain]);
        try {
            $sendId = MailSend::enqueue([
                'to' => $email,
                'subject' => $subject,
                'text' => $body,
                'client_id' => $clientId,
                'dedupe_key' => 'client_verify:' . $clientId . ':' . $vid,
                'meta' => ['kind' => 'client_email_verify', 'verification_id' => $vid],
            ]);
            if ($sendId > 0 && class_exists('MailDrain', false)) {
                MailDrain::runOne($sendId);
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        // Store email on client card / channel for later matching.
        if (class_exists('ClientsRepository', false)) {
            $row = ClientsRepository::find($clientId);
            if (is_array($row) && trim((string)($row['mail'] ?? '')) === '') {
                try {
                    $data = $row;
                    $data['mail'] = $email;
                    // update expects full dataFromPost shape — patch mail only
                    Database::pdo()->prepare('UPDATE base_clients SET mail = ? WHERE id = ?')
                        ->execute([$email, $clientId]);
                } catch (Throwable $e) {
                    // non-fatal
                }
            }
        }
        if (class_exists('ClientChannelsRepository', false) && ClientChannelsRepository::tableReady()) {
            try {
                $norm = ClientChannelsRepository::normalize('email', $email);
                ClientChannelsRepository::merge($clientId, [[
                    'type' => 'email',
                    'value' => $email,
                    'value_norm' => $norm !== '' ? $norm : $email,
                    'label' => '',
                    'is_primary' => 0,
                ]]);
            } catch (Throwable $e) {
                // optional channel write
            }
        }

        return [
            'ok' => true,
            'verification_id' => $vid,
            'email' => $email,
            'domain' => $domain,
            'expires_at' => $expires,
        ];
    }

    /**
     * Try to consume a pasted code for this client.
     *
     * @return array{ok:bool,error?:string,elevated?:bool}
     */
    public static function tryConsumeCode(int $clientId, string $text): array
    {
        if ($clientId < 1 || !self::tableReady()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }
        $code = self::extractCode($text);
        if ($code === null) {
            return ['ok' => false, 'error' => 'not_code'];
        }
        if (class_exists(AiEmpQaContext::class, false) && AiEmpQaContext::blocksSideEffects()) {
            $expected = AiEmpQaContext::getSecret('email_verify_code');
            if ($expected === '' || !hash_equals($expected, $code)) {
                AiEmpQaContext::noteBlocked('email_verify_confirm');
                $fail = ['ok' => false, 'dry_run' => true, 'qa' => true, 'error' => t('clients.verify.err.bad_code')];
                AiEmpQaContext::noteDryRun('email_verify_confirm', $fail);
                return $fail;
            }
            AiEmpQaContext::noteBlocked('email_verify_confirm');
            $ok = [
                'ok' => true,
                'dry_run' => true,
                'qa' => true,
                'elevated' => true,
                'message' => 'qa_verify_confirmed',
            ];
            AiEmpQaContext::noteDryRun('email_verify_confirm', $ok);
            return $ok;
        }
        $pending = self::findPending($clientId);
        if ($pending === null) {
            return ['ok' => false, 'error' => t('clients.verify.err.none')];
        }
        $id = (int)$pending['id'];
        $attempts = (int)($pending['attempts'] ?? 0);
        if ($attempts >= self::MAX_ATTEMPTS) {
            return ['ok' => false, 'error' => t('clients.verify.err.attempts')];
        }
        $hash = hash('sha256', $code);
        if (!hash_equals((string)$pending['code_hash'], $hash)) {
            Database::pdo()->prepare(
                'UPDATE base_client_verifications SET attempts = attempts + 1 WHERE id = ?'
            )->execute([$id]);
            return ['ok' => false, 'error' => t('clients.verify.err.bad_code')];
        }
        $now = time();
        Database::pdo()->prepare(
            'UPDATE base_client_verifications SET verified_at = ?, attempts = attempts + 1 WHERE id = ?'
        )->execute([$now, $id]);

        if (class_exists('ClientsRepository', false)) {
            ClientsRepository::setTrustTier($clientId, ClientsRepository::TRUST_VERIFIED);
            $email = (string)($pending['email'] ?? '');
            if ($email !== '') {
                Database::pdo()->prepare('UPDATE base_clients SET mail = ? WHERE id = ? AND (mail = \'\' OR mail IS NULL)')
                    ->execute([$email, $clientId]);
            }
        }
        if (class_exists('ClientMessengerLead', false)) {
            ClientMessengerLead::elevateDeal($clientId);
        }

        return ['ok' => true, 'elevated' => true];
    }

    /** True when the whole message looks like a verification code (digits or short alnum). */
    public static function looksLikeCode(string $text): bool
    {
        return self::extractCode($text) !== null;
    }

    private static function extractCode(string $text): ?string
    {
        $t = trim($text);
        if ($t === '') {
            return null;
        }
        // Exact 6 digits, or "code: 123456" in any language of the dictionaries
        if (preg_match('/^\d{' . self::CODE_LEN . '}$/', $t)) {
            return $t;
        }
        if (preg_match('/\b' . I18n::wordsRe('clients.words.code') . '[:：\s]+([0-9]{' . self::CODE_LEN . '})\b/iu', $t, $m)) {
            return $m[1];
        }
        if (preg_match('/\b([0-9]{' . self::CODE_LEN . '})\b/', $t, $m) && strlen($t) <= 24) {
            return $m[1];
        }
        return null;
    }

    private static function generateCode(): string
    {
        $n = random_int(0, 999999);
        return str_pad((string)$n, self::CODE_LEN, '0', STR_PAD_LEFT);
    }

    /** @return array<string,mixed>|null */
    private static function findPending(int $clientId): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT id, client_id, email, domain, code_hash, attempts, expires_at, verified_at, created_at
             FROM base_client_verifications
             WHERE client_id = ? AND verified_at = 0 AND expires_at > ?
             ORDER BY id DESC LIMIT 1'
        );
        $st->execute([$clientId, time()]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}
