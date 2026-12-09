<?php
declare(strict_types=1);

/**
 * Surface A (/agent/mail/*) ops — agent_token; SMTP password is always masked in responses.
 */
final class MailAgentOps
{
    public static function register(): void
    {
        AgentOps::registerModuleOp('GET', '/agent/mail/settings', 'mail.settings.get', [self::class, 'settingsGet'], [
            'description' => 'SMTP settings from cfg/modules/mail.ini (password masked) + pending queue count',
        ]);
        AgentOps::registerModuleOp('POST', '/agent/mail/settings', 'mail.settings.save', [self::class, 'settingsSave'], [
            'description' => 'Save mail.ini; only keys present in the body are changed; masked smtp_pass keeps the password',
            'body' => [
                'smtp_host',
                'smtp_port',
                'smtp_encryption',
                'smtp_user',
                'smtp_pass',
                'from_email',
                'from_name',
                'reply_to',
            ],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/mail/test', 'mail.test', [self::class, 'test'], [
            'description' => 'Send a test email synchronously through the configured SMTP',
            'body' => ['to', 'subject', 'text'],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/mail/sends', 'mail.sends.list', [self::class, 'sendsList'], [
            'description' => 'List base_mail_sends (no bodies); filters: status (1|2|3|4|100), q, limit (<=200), page',
            'query' => ['status', 'q', 'limit', 'page'],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/mail/mx', 'mail.mx.check', [self::class, 'mxCheck'], [
            'description' => 'DNS/MX probe for an email address (no SMTP test send)',
            'query' => ['email'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/mail/pilot-repair', 'mail.pilot.repair', [self::class, 'pilotRepair'], [
            'description' => 'Repair CRM mail binds (comms rebind, external_id normalize, ensure CRM log for sent ids, optional QA purge, invalid-addr mark, mark_bounced, process_bounce_msg_ids, get_comm_ids). Body: rebinds[{id,company_id,deal_id,client_id,external_id}], ensure_send_ids[], purge_comm_ids[], mark_invalid[{addr,reason,send_id}], mark_bounced[{send_id,reason,permanent}], bind_sends, normalize_external_ids=1',
            'body' => [
                'rebinds',
                'ensure_send_ids',
                'purge_comm_ids',
                'mark_invalid',
                'normalize_external_ids',
                'bind_sends',
                'mark_bounced',
                'process_bounce_msg_ids',
                'get_comm_ids',
            ],
        ]);

        $routes = [
            '/agent/mail/settings' => ['GET', 'POST'],
            '/agent/mail/test' => ['POST'],
            '/agent/mail/sends' => ['GET'],
            '/agent/mail/mx' => ['GET'],
            '/agent/mail/pilot-repair' => ['POST'],
        ];
        foreach ($routes as $path => $methods) {
            ModuleManager::registerRoute($path, [
                'module' => 'mail',
                'public' => true,
                'csrf' => false,
                'methods' => $methods,
                'handler' => static function (): void {
                    require_once base_path('app/agent_http.php');
                },
            ]);
        }
    }

    /** @return array<string,mixed> */
    public static function settingsGet(): array
    {
        return [
            'ok' => true,
            'settings' => MailConfig::formValues(),
            'queue_ready' => MailSendsRepository::tableReady(),
            'pending' => MailSendsRepository::countPending(),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function settingsSave(): array
    {
        $in = AgentOps::requestInput();
        try {
            MailConfig::saveFromPost($in);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }

        return array_merge(self::settingsGet(), ['message' => 'saved']);
    }

    /** @return array<string,mixed> */
    public static function test(): array
    {
        $in = AgentOps::requestInput();
        $to = trim((string)($in['to'] ?? ''));
        if ($to === '') {
            return ['ok' => false, 'error' => 'to required', 'http' => 400];
        }
        $res = MailSend::sendTest($to, (string)($in['subject'] ?? ''), (string)($in['text'] ?? ''));
        $res['http'] = $res['ok'] ? 200 : 502;

        return $res;
    }

    /** @return array<string,mixed> */
    public static function sendsList(): array
    {
        $in = AgentOps::requestInput();
        $status = isset($in['status']) && $in['status'] !== '' ? (int)$in['status'] : -1;
        $limit = min(200, max(1, (int)($in['limit'] ?? 50)));
        $page = max(1, (int)($in['page'] ?? 1));
        $result = MailSendsRepository::list([
            'status' => $status,
            'q' => (string)($in['q'] ?? ''),
            'limit' => $limit,
            'offset' => ($page - 1) * $limit,
        ]);

        return [
            'ok' => true,
            'total' => $result['total'],
            'page' => $page,
            'per_page' => $limit,
            'pending' => MailSendsRepository::countPending(),
            'items' => $result['items'],
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function mxCheck(): array
    {
        $in = AgentOps::requestInput();
        $email = trim((string)($in['email'] ?? ''));
        if ($email === '') {
            return ['ok' => false, 'error' => 'email required', 'http' => 400];
        }
        $res = MailMx::check($email);
        $res['blocked'] = MailInvalid::isBlocked($email);
        $res['http'] = 200;
        return $res;
    }

    /**
     * One-shot ops repair for the outbound mail pilot (agent_token).
     *
     * @return array<string,mixed>
     */
    public static function pilotRepair(): array
    {
        $in = AgentOps::requestInput();
        $out = [
            'ok' => true,
            'normalized_external_ids' => 0,
            'rebinds' => [],
            'ensure' => [],
            'purged' => 0,
            'invalid_marked' => [],
            'bind_sends' => [],
            'bounced' => [],
            'bounce_processed' => [],
            'comms' => [],
            'http' => 200,
        ];

        $getIds = is_array($in['get_comm_ids'] ?? null) ? $in['get_comm_ids'] : [];
        if ($getIds !== [] && class_exists(CrmCommunicationsRepository::class, false)) {
            foreach ($getIds as $gid) {
                $gid = (int)$gid;
                $row = CrmCommunicationsRepository::find($gid);
                if ($row !== null) {
                    $out['comms'][] = [
                        'id' => (int)$row['id'],
                        'company_id' => (int)$row['company_id'],
                        'deal_id' => (int)$row['deal_id'],
                        'client_id' => (int)$row['client_id'],
                        'external_id' => (string)$row['external_id'],
                        'dedupe_key' => (string)($row['dedupe_key'] ?? ''),
                        'subject' => (string)($row['subject'] ?? ''),
                        'channel' => (string)($row['channel'] ?? ''),
                        'direction' => (string)($row['direction'] ?? ''),
                    ];
                } else {
                    $out['comms'][] = ['id' => $gid, 'missing' => true];
                }
            }
        }

        if (!empty($in['normalize_external_ids'])) {
            $out['normalized_external_ids'] = MailCrmBridge::normalizeLegacyExternalIds();
        }

        // Patch META_JSON CRM context on already-queued/sent rows, then ensure log.
        $bindSends = is_array($in['bind_sends'] ?? null) ? $in['bind_sends'] : [];
        foreach ($bindSends as $bs) {
            if (!is_array($bs)) {
                continue;
            }
            $sid = (int)($bs['send_id'] ?? $bs['id'] ?? 0);
            if ($sid < 1) {
                continue;
            }
            $row = MailSendsRepository::find($sid);
            if ($row === null) {
                $out['bind_sends'][] = ['send_id' => $sid, 'ok' => false, 'error' => 'not_found'];
                continue;
            }
            $meta = [];
            $raw = trim((string)($row['META_JSON'] ?? ''));
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                $meta = is_array($decoded) ? $decoded : [];
            }
            $crm = MailCrmBridge::crmContextFromInput($bs + $meta);
            $meta = MailCrmBridge::mergeIntoMeta($meta, $crm);
            $clientId = $crm['client_id'] > 0 ? $crm['client_id'] : (int)$row['CLIENT_ID'];
            Database::pdo()->prepare(
                'UPDATE base_mail_sends SET META_JSON = ?, CLIENT_ID = ? WHERE ID = ?'
            )->execute([
                json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null,
                $clientId,
                $sid,
            ]);
            $out['bind_sends'][] = ['send_id' => $sid, 'ok' => true, 'crm' => $crm];
        }

        $rebinds = is_array($in['rebinds'] ?? null) ? $in['rebinds'] : [];
        foreach ($rebinds as $rb) {
            if (!is_array($rb)) {
                continue;
            }
            $cid = (int)($rb['id'] ?? 0);
            if ($cid < 1) {
                continue;
            }
            $bind = [];
            foreach (['company_id', 'deal_id', 'client_id', 'external_id', 'dedupe_key'] as $k) {
                if (array_key_exists($k, $rb)) {
                    $bind[$k] = $rb[$k];
                }
            }
            $ok = MailCrmBridge::repairCommunication($cid, $bind);
            $out['rebinds'][] = ['id' => $cid, 'ok' => $ok, 'bind' => $bind];
        }

        $ensure = is_array($in['ensure_send_ids'] ?? null) ? $in['ensure_send_ids'] : [];
        foreach ($ensure as $sid) {
            $sid = (int)$sid;
            if ($sid < 1) {
                continue;
            }
            $row = MailSendsRepository::find($sid);
            if ($row === null) {
                $out['ensure'][] = ['send_id' => $sid, 'ok' => false, 'error' => 'not_found'];
                continue;
            }
            $status = (int)($row['STATUS'] ?? 0);
            if (!in_array($status, [MailSendsRepository::STATUS_SENT, MailSendsRepository::STATUS_BOUNCED], true)) {
                $out['ensure'][] = ['send_id' => $sid, 'ok' => false, 'error' => 'not_sent', 'status' => $status];
                continue;
            }
            $log = MailCrmBridge::logOutboundAfterSend($row, (string)($row['MESSAGE_ID'] ?? ''));
            $out['ensure'][] = ['send_id' => $sid, 'ok' => empty($log['skipped']) || !empty($log['duplicate'])] + $log;
        }

        $purge = is_array($in['purge_comm_ids'] ?? null) ? $in['purge_comm_ids'] : [];
        if ($purge !== [] && class_exists(CrmCommunicationsRepository::class, false)) {
            $out['purged'] = CrmCommunicationsRepository::deleteByIds($purge);
        }

        $invalid = is_array($in['mark_invalid'] ?? null) ? $in['mark_invalid'] : [];
        foreach ($invalid as $row) {
            if (!is_array($row)) {
                continue;
            }
            $addr = (string)($row['addr'] ?? $row['email'] ?? '');
            if ($addr === '') {
                continue;
            }
            MailInvalid::mark(
                $addr,
                (string)($row['reason'] ?? MailInvalid::REASON_BOUNCE),
                (int)($row['send_id'] ?? 0),
                (string)($row['detail'] ?? '')
            );
            $out['invalid_marked'][] = ['addr' => SmtpClient::cleanAddr($addr), 'blocked' => MailInvalid::isBlocked($addr)];
        }

        $bounced = is_array($in['mark_bounced'] ?? null) ? $in['mark_bounced'] : [];
        foreach ($bounced as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sid = (int)($row['send_id'] ?? $row['id'] ?? 0);
            if ($sid < 1) {
                continue;
            }
            $reason = (string)($row['reason'] ?? 'permanent delivery failure');
            $perm = !array_key_exists('permanent', $row) || !empty($row['permanent']);
            MailSendsRepository::markBounced($sid, $reason, (string)($row['message_id'] ?? ''), $perm);
            $fresh = MailSendsRepository::find($sid);
            $out['bounced'][] = [
                'send_id' => $sid,
                'status' => (int)($fresh['STATUS'] ?? 0),
                'permanent' => $perm,
            ];
            if ($perm && $fresh !== null) {
                MailInvalid::mark(
                    (string)$fresh['TO_ADDR'],
                    MailInvalid::REASON_BOUNCE,
                    $sid,
                    $reason
                );
                MailCrmBridge::logBounce($fresh, $reason, 0);
            }
        }

        $bounceMsgs = is_array($in['process_bounce_msg_ids'] ?? null) ? $in['process_bounce_msg_ids'] : [];
        foreach ($bounceMsgs as $mid) {
            $mid = (int)$mid;
            if ($mid < 1 || !class_exists(MailMessagesRepository::class, false)) {
                continue;
            }
            $msg = MailMessagesRepository::find($mid);
            if ($msg === null) {
                $out['bounce_processed'][] = ['message_id' => $mid, 'ok' => false, 'error' => 'not_found'];
                continue;
            }
            $payload = [
                'from_addr' => (string)($msg['FROM_ADDR'] ?? ''),
                'from_name' => (string)($msg['FROM_NAME'] ?? ''),
                'subject' => (string)($msg['SUBJECT'] ?? ''),
                'body_text' => (string)($msg['BODY_TEXT'] ?? ''),
                'body_html' => (string)($msg['BODY_HTML'] ?? ''),
                'meta' => [],
            ];
            $rawMeta = trim((string)($msg['META_JSON'] ?? ''));
            if ($rawMeta !== '') {
                $decoded = json_decode($rawMeta, true);
                if (is_array($decoded)) {
                    $payload['meta'] = $decoded;
                }
            }
            $res = MailBounce::handleInbound($mid, $payload, (int)($msg['EMPLOYEE_ID'] ?? 0));
            $out['bounce_processed'][] = ['message_id' => $mid] + $res;
        }

        return $out;
    }
}
