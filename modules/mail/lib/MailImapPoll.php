<?php
declare(strict_types=1);

/** Poll enabled IMAP accounts and store new messages. */
final class MailImapPoll
{
    /**
     * @return array{ok:bool,accounts:int,fetched:int,inserted:int,errors:int,message:string}
     */
    public static function run(int $maxAccounts = 20): array
    {
        $accounts = MailAccountsRepository::listEnabledForPoll();
        $fetched = 0;
        $inserted = 0;
        $errors = 0;
        $n = 0;
        foreach ($accounts as $acc) {
            if ($n >= $maxAccounts) {
                break;
            }
            $n++;
            $r = self::pollOne($acc);
            $fetched += (int)($r['fetched'] ?? 0);
            $inserted += (int)($r['inserted'] ?? 0);
            if (empty($r['ok'])) {
                $errors++;
            }
        }
        return [
            'ok' => $errors === 0,
            'accounts' => $n,
            'fetched' => $fetched,
            'inserted' => $inserted,
            'errors' => $errors,
            'message' => 'accounts=' . $n . ' inserted=' . $inserted . ' errors=' . $errors,
        ];
    }

    /**
     * @param array<string,mixed> $acc
     * @return array{ok:bool,fetched:int,inserted:int,error:string}
     */
    public static function pollOne(array $acc): array
    {
        $id = (int)($acc['ID'] ?? 0);
        $out = ['ok' => false, 'fetched' => 0, 'inserted' => 0, 'error' => ''];
        $res = ImapClient::fetchNew([
            'host' => (string)($acc['IMAP_HOST'] ?? ''),
            'port' => (int)($acc['IMAP_PORT'] ?? 993),
            'encryption' => (string)($acc['IMAP_ENCRYPTION'] ?? 'ssl'),
            'user' => (string)($acc['IMAP_USER'] ?? ''),
            'pass' => (string)($acc['IMAP_PASS'] ?? ''),
            'folder' => (string)($acc['IMAP_FOLDER'] ?? 'INBOX'),
        ], (int)($acc['LAST_UID'] ?? 0));
        if (!$res['ok']) {
            $out['error'] = $res['error'];
            MailAccountsRepository::touchPoll($id, (int)($acc['LAST_UID'] ?? 0), $res['error']);
            return $out;
        }
        $out['fetched'] = count($res['messages']);
        $employeeId = (int)($acc['EMPLOYEE_ID'] ?? 0);
        foreach ($res['messages'] as $msg) {
            $up = MailMessagesRepository::upsertFromImap([
                'account_id' => $id,
                'employee_id' => $employeeId,
                'imap_uid' => (int)($msg['imap_uid'] ?? 0),
                'message_id' => (string)($msg['message_id'] ?? ''),
                'from_addr' => (string)($msg['from_addr'] ?? ''),
                'from_name' => (string)($msg['from_name'] ?? ''),
                'to_addrs' => (string)($msg['to_addrs'] ?? ''),
                'cc_addrs' => (string)($msg['cc_addrs'] ?? ''),
                'subject' => (string)($msg['subject'] ?? ''),
                'body_text' => (string)($msg['body_text'] ?? ''),
                'body_html' => (string)($msg['body_html'] ?? ''),
                'received_at' => (int)($msg['received_at'] ?? time()),
                'seen' => !empty($msg['seen']),
                'meta' => is_array($msg['meta'] ?? null) ? $msg['meta'] : [],
            ]);
            $msgId = (int)($up['id'] ?? 0);
            if ($msgId > 0 && !empty($up['created'])) {
                $out['inserted']++;
            }
            if ($msgId > 0 && (!empty($up['created']) || !empty($up['repaired']))) {
                $attachments = is_array($msg['attachments'] ?? null) ? $msg['attachments'] : [];
                $bounce = class_exists(MailBounce::class, false)
                    ? MailBounce::handleInbound($msgId, $msg, $employeeId)
                    : ['is_bounce' => false, 'wake' => false];
                // DSN/bounce: never treat as a prospect reply; wake via mail.bounce instead.
                if (empty($bounce['is_bounce'])) {
                    EventBus::emit('mail.message.received', [
                        'message_id' => $msgId,
                        'account_id' => $id,
                        'employee_id' => $employeeId,
                        'from' => (string)($msg['from_addr'] ?? ''),
                        'subject' => (string)($msg['subject'] ?? ''),
                        'preview' => mb_substr(trim((string)($msg['body_text'] ?? '')), 0, 500),
                        'attachments' => $attachments,
                    ]);
                    // RM-14: route attachments (bank statements, etc.) before/alongside AI wake.
                    EventBus::emit('mail.inbound.route', [
                        'handled' => false,
                        'purpose' => '',
                        'result' => null,
                        'message_id' => $msgId,
                        'account_id' => $id,
                        'employee_id' => $employeeId,
                        'from' => (string)($msg['from_addr'] ?? ''),
                        'subject' => (string)($msg['subject'] ?? ''),
                        'attachments' => $attachments,
                        'source' => 'mail',
                    ]);
                }
            }
        }
        MailAccountsRepository::touchPoll($id, (int)$res['max_uid'], '');
        $out['ok'] = true;
        return $out;
    }
}
