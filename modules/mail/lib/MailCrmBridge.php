<?php
declare(strict_types=1);

/**
 * Persist CRM company/deal/client context on mail drafts → sends, and log
 * communications system-side after SMTP success (not dependent on the LLM).
 */
final class MailCrmBridge
{
    /**
     * Staff compose URL that creates a draft bound to CRM/project and opens the editor.
     *
     * @param array{to?:string,to_name?:string,subject?:string,deal_id?:int,company_id?:int,client_id?:int,project_id?:int,ret?:string} $opts
     */
    public static function composeUrl(array $opts): string
    {
        $q = [];
        $to = trim((string)($opts['to'] ?? ''));
        if ($to !== '') {
            $q['to'] = $to;
        }
        $toName = trim((string)($opts['to_name'] ?? ''));
        if ($toName !== '') {
            $q['to_name'] = $toName;
        }
        $subject = trim((string)($opts['subject'] ?? ''));
        if ($subject !== '') {
            $q['subject'] = $subject;
        }
        foreach (['deal_id', 'company_id', 'client_id', 'project_id'] as $k) {
            $v = (int)($opts[$k] ?? 0);
            if ($v > 0) {
                $q[$k] = $v;
            }
        }
        $ret = trim((string)($opts['ret'] ?? ''));
        if ($ret !== '' && str_starts_with($ret, '/')) {
            $q['ret'] = $ret;
        }

        return '/mail/drafts/new' . ($q !== [] ? ('?' . http_build_query($q)) : '');
    }

    /** True when mail draft compose is available for the current staff user. */
    public static function canCompose(): bool
    {
        return ModuleManager::isEnabled('mail')
            && class_exists('MailAccess', false)
            && MailAccess::canDraft();
    }

    public static function externalId(int $sendId): string
    {
        return $sendId > 0 ? ('mail_send:' . $sendId) : '';
    }

    public static function dedupeKey(int $sendId): string
    {
        return self::externalId($sendId);
    }

    /**
     * Extract CRM bind fields from agent/API input (top-level or nested meta).
     *
     * @param array<string,mixed> $data
     * @return array{company_id:int,deal_id:int,client_id:int,touch_kind:string}
     */
    public static function crmContextFromInput(array $data): array
    {
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $company = max(0, (int)($data['company_id'] ?? $meta['company_id'] ?? 0));
        $deal = max(0, (int)($data['deal_id'] ?? $meta['deal_id'] ?? 0));
        $client = max(0, (int)($data['client_id'] ?? $meta['client_id'] ?? 0));
        $touch = strtolower(trim((string)($data['touch_kind'] ?? $meta['touch_kind'] ?? '')));
        if ($touch === '' && !empty($data['is_reply'])) {
            $touch = 'reply';
        }
        if ($touch !== 'reply' && $touch !== 'initiative') {
            $touch = 'initiative';
        }
        return [
            'company_id' => $company,
            'deal_id' => $deal,
            'client_id' => $client,
            'touch_kind' => $touch,
        ];
    }

    /**
     * @param array<string,mixed> $row draft DB row
     * @return array{company_id:int,deal_id:int,client_id:int,touch_kind:string}
     */
    public static function crmContextFromDraftRow(array $row): array
    {
        $meta = [];
        $raw = trim((string)($row['META_JSON'] ?? ''));
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            $meta = is_array($decoded) ? $decoded : [];
        }
        $ctx = self::crmContextFromInput($meta + [
            'client_id' => (int)($row['CLIENT_ID'] ?? 0),
            'company_id' => (int)($meta['company_id'] ?? 0),
            'deal_id' => (int)($meta['deal_id'] ?? 0),
            'touch_kind' => (string)($meta['touch_kind'] ?? ''),
        ]);
        if ($ctx['client_id'] < 1) {
            $ctx['client_id'] = max(0, (int)($row['CLIENT_ID'] ?? 0));
        }
        return $ctx;
    }

    /**
     * @param array<string,mixed> $meta
     * @param array{company_id?:int,deal_id?:int,client_id?:int,touch_kind?:string} $crm
     * @return array<string,mixed>
     */
    public static function mergeIntoMeta(array $meta, array $crm): array
    {
        foreach (['company_id', 'deal_id', 'client_id'] as $k) {
            if (isset($crm[$k]) && (int)$crm[$k] > 0) {
                $meta[$k] = (int)$crm[$k];
            }
        }
        if (isset($crm['touch_kind']) && in_array((string)$crm['touch_kind'], ['initiative', 'reply'], true)) {
            $meta['touch_kind'] = (string)$crm['touch_kind'];
        }
        return $meta;
    }

    /**
     * Meta payload for MailSend::enqueue from a draft row.
     *
     * @param array<string,mixed> $draft
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    public static function sendMetaFromDraft(array $draft, array $extra = []): array
    {
        $prev = [];
        $raw = trim((string)($draft['META_JSON'] ?? ''));
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            $prev = is_array($decoded) ? $decoded : [];
        }
        $crm = self::crmContextFromDraftRow($draft);
        $meta = self::mergeIntoMeta(array_merge($prev, $extra), $crm);
        $meta['source'] = (string)($meta['source'] ?? 'mail_draft');
        $meta['draft_id'] = (int)($draft['ID'] ?? $meta['draft_id'] ?? 0);
        return $meta;
    }

    /**
     * @param array<string,mixed> $sendRow base_mail_sends row
     * @return array{company_id:int,deal_id:int,client_id:int,touch_kind:string}
     */
    public static function crmContextFromSendRow(array $sendRow): array
    {
        $meta = [];
        $raw = trim((string)($sendRow['META_JSON'] ?? ''));
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            $meta = is_array($decoded) ? $decoded : [];
        }
        $ctx = self::crmContextFromInput($meta);
        if ($ctx['client_id'] < 1) {
            $ctx['client_id'] = max(0, (int)($sendRow['CLIENT_ID'] ?? 0));
        }
        return $ctx;
    }

    /**
     * System-side CRM log after SMTP accepted the message. Idempotent via dedupe_key.
     *
     * @param array<string,mixed> $sendRow
     * @return array{id:int,duplicate:bool,skipped:bool,reason:string}
     */
    public static function logOutboundAfterSend(array $sendRow, string $messageId = ''): array
    {
        $out = ['id' => 0, 'duplicate' => false, 'skipped' => true, 'reason' => 'crm_unavailable'];
        if (!class_exists(CrmCommunicationsRepository::class, false)
            || !CrmCommunicationsRepository::tableReady()
        ) {
            return $out;
        }
        $sendId = (int)($sendRow['ID'] ?? 0);
        if ($sendId < 1) {
            $out['reason'] = 'no_send_id';
            return $out;
        }
        $crm = self::crmContextFromSendRow($sendRow);
        if ($crm['company_id'] < 1 && $crm['deal_id'] < 1 && $crm['client_id'] < 1) {
            $out['reason'] = 'no_crm_context';
            return $out;
        }
        $authorId = (int)($sendRow['ID_OPERATOR'] ?? 0);
        $subject = (string)($sendRow['SUBJECT'] ?? '');
        $to = (string)($sendRow['TO_ADDR'] ?? '');
        $summary = $to !== '' ? ('To: ' . $to) : $subject;
        $body = trim((string)($sendRow['BODY_TEXT'] ?? ''));
        if ($body === '') {
            $body = trim(strip_tags((string)($sendRow['BODY_HTML'] ?? '')));
        }
        if (mb_strlen($body) > 4000) {
            $body = mb_substr($body, 0, 4000);
        }
        $ext = self::externalId($sendId);
        $dedupe = self::dedupeKey($sendId);
        try {
            $res = CrmCommunicationsRepository::log([
                'channel' => 'mail',
                'direction' => 'out',
                'touch_kind' => $crm['touch_kind'],
                'company_id' => $crm['company_id'],
                'deal_id' => $crm['deal_id'],
                'client_id' => $crm['client_id'],
                'external_id' => $ext,
                'dedupe_key' => $dedupe,
                'subject' => $subject,
                'summary' => $summary,
                'body' => $body !== '' ? $body : null,
            ], $authorId);
            return [
                'id' => (int)($res['id'] ?? 0),
                'duplicate' => !empty($res['duplicate']),
                'skipped' => false,
                'reason' => '',
            ];
        } catch (Throwable $e) {
            // QA dry-run or opt_out / synthetic refuse — do not fail the SMTP path.
            if (class_exists(CrmQaDryRunException::class, false) && $e instanceof CrmQaDryRunException) {
                return ['id' => 0, 'duplicate' => false, 'skipped' => true, 'reason' => 'qa_dry_run'];
            }
            error_log('[mail] CRM log after send #' . $sendId . ': ' . $e->getMessage());
            return ['id' => 0, 'duplicate' => false, 'skipped' => true, 'reason' => $e->getMessage()];
        }
    }

    /**
     * Log bounce against the original CRM context (inbound / reply touch — not a prospect reply).
     *
     * @param array<string,mixed> $sendRow
     * @return array{id:int,duplicate:bool}
     */
    public static function logBounce(array $sendRow, string $reason, int $inboundMsgId = 0): array
    {
        if (!class_exists(CrmCommunicationsRepository::class, false)
            || !CrmCommunicationsRepository::tableReady()
        ) {
            return ['id' => 0, 'duplicate' => false];
        }
        $sendId = (int)($sendRow['ID'] ?? 0);
        $crm = self::crmContextFromSendRow($sendRow);
        $dedupe = 'mail_bounce:' . $sendId;
        try {
            return CrmCommunicationsRepository::log([
                'channel' => 'mail',
                'direction' => 'in',
                'touch_kind' => 'reply',
                'company_id' => $crm['company_id'],
                'deal_id' => $crm['deal_id'],
                'client_id' => $crm['client_id'],
                'external_id' => $inboundMsgId > 0 ? ('mail_msg:' . $inboundMsgId) : ('mail_bounce:' . $sendId),
                'dedupe_key' => $dedupe,
                'subject' => 'Bounce: ' . (string)($sendRow['SUBJECT'] ?? ''),
                'summary' => 'Delivery failed for ' . (string)($sendRow['TO_ADDR'] ?? '') . ': ' . $reason,
                'body' => $reason,
                'refusal_reason' => mb_substr($reason, 0, 255),
            ], (int)($sendRow['ID_OPERATOR'] ?? 0));
        } catch (Throwable $e) {
            if (class_exists(CrmQaDryRunException::class, false) && $e instanceof CrmQaDryRunException) {
                return ['id' => 0, 'duplicate' => false];
            }
            error_log('[mail] CRM bounce log #' . $sendId . ': ' . $e->getMessage());
            return ['id' => 0, 'duplicate' => false];
        }
    }

    /**
     * Repair company/deal/client on an existing communication (no duplicate insert).
     *
     * @param array{company_id?:int,deal_id?:int,client_id?:int,external_id?:string} $bind
     */
    public static function repairCommunication(int $commId, array $bind): bool
    {
        if ($commId < 1 || !class_exists(CrmCommunicationsRepository::class, false)
            || !CrmCommunicationsRepository::tableReady()
        ) {
            return false;
        }
        return CrmCommunicationsRepository::rebind($commId, $bind);
    }

    /**
     * Normalize legacy external_id values like send11 → mail_send:11.
     *
     * @return int rows updated
     */
    public static function normalizeLegacyExternalIds(): int
    {
        if (!class_exists(CrmCommunicationsRepository::class, false)
            || !CrmCommunicationsRepository::tableReady()
        ) {
            return 0;
        }
        $pdo = Database::pdo();
        $st = $pdo->query(
            "SELECT id, external_id, dedupe_key FROM base_crm_communications
             WHERE channel = 'mail' AND (
               external_id REGEXP '^send[0-9]+$'
               OR dedupe_key REGEXP '^send[0-9]+$'
             )"
        );
        if ($st === false) {
            return 0;
        }
        $n = 0;
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $ext = (string)($row['external_id'] ?? '');
            $dedupe = (string)($row['dedupe_key'] ?? '');
            $sendId = 0;
            if (preg_match('/^send(\d+)$/', $ext, $m)) {
                $sendId = (int)$m[1];
            } elseif (preg_match('/^send(\d+)$/', $dedupe, $m)) {
                $sendId = (int)$m[1];
            }
            if ($sendId < 1) {
                continue;
            }
            $canon = self::externalId($sendId);
            $sets = ['external_id = ?'];
            $params = [$canon];
            if ($dedupe === '' || preg_match('/^send\d+$/', $dedupe)) {
                // Keep existing unique dedupe if already mail_send:; only rewrite sendN.
                $sets[] = 'dedupe_key = ?';
                $params[] = $canon;
            }
            $params[] = (int)$row['id'];
            try {
                $pdo->prepare('UPDATE base_crm_communications SET ' . implode(', ', $sets) . ' WHERE id = ?')
                    ->execute($params);
                $n++;
            } catch (Throwable $e) {
                // Unique collision on dedupe_key — leave row, still fix external_id alone.
                try {
                    $pdo->prepare('UPDATE base_crm_communications SET external_id = ? WHERE id = ?')
                        ->execute([$canon, (int)$row['id']]);
                    $n++;
                } catch (Throwable $e2) {
                    // ignore
                }
            }
        }
        return $n;
    }
}
