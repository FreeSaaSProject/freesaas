<?php
declare(strict_types=1);

/** Drain pending base_mail_sends through per-mailbox SmtpClient. */
final class MailDrain
{
    /**
     * @return array{processed:int,sent:int,skipped:int,errors:int,configured:bool,items:list<array<string,mixed>>}
     */
    public static function run(int $limit = 20): array
    {
        $out = [
            'processed' => 0,
            'sent' => 0,
            'skipped' => 0,
            'errors' => 0,
            'configured' => MailAccountsRepository::hasAnySmtp(),
            'items' => [],
        ];
        // Nothing usable yet: leave rows pending so they go out once a mailbox SMTP is set up.
        if (!$out['configured']) {
            return $out;
        }
        foreach (MailSendsRepository::claimPending($limit) as $row) {
            self::tally($out, self::processRow($row));
        }
        return $out;
    }

    /**
     * Send one pending row right now (test send / UI "send now").
     *
     * @return array<string,mixed> result item; status=error with reason when not sendable
     */
    public static function runOne(int $id): array
    {
        $row = MailSendsRepository::find($id);
        if ($row === null) {
            return ['id' => $id, 'status' => 'error', 'reason' => t('mail.err.not_pending')];
        }
        $transport = self::transportForRow($row);
        if (empty($transport['configured'])) {
            return ['id' => $id, 'status' => 'error', 'reason' => t('mail.err.not_configured')];
        }
        $claimed = MailSendsRepository::claimById($id);
        if ($claimed === null) {
            return ['id' => $id, 'status' => 'error', 'reason' => t('mail.err.not_pending')];
        }
        return self::processRow($claimed);
    }

    /**
     * @param array<string,mixed> $out
     * @param array<string,mixed> $item
     */
    private static function tally(array &$out, array $item): void
    {
        $out['processed']++;
        $out['items'][] = $item;
        $status = (string)($item['status'] ?? '');
        if ($status === 'sent') {
            $out['sent']++;
        } elseif ($status === 'skipped') {
            $out['skipped']++;
        } else {
            $out['errors']++;
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function transportForRow(array $row): array
    {
        $accountId = (int)($row['ACCOUNT_ID'] ?? 0);
        if ($accountId < 1) {
            $metaRaw = (string)($row['META_JSON'] ?? '');
            if ($metaRaw !== '') {
                $meta = json_decode($metaRaw, true);
                if (is_array($meta)) {
                    $accountId = max(0, (int)($meta['account_id'] ?? 0));
                }
            }
        }
        $acc = $accountId > 0 ? MailAccountsRepository::find($accountId) : null;
        if ($acc === null) {
            $acc = MailAccountsRepository::findDefaultOutbound();
        }

        return MailAccountsRepository::resolveSmtp($acc);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function processRow(array $row): array
    {
        $id = (int)($row['ID'] ?? 0);
        $to = (string)($row['TO_ADDR'] ?? '');

        if (SmtpClient::cleanAddr($to) === '') {
            MailSendsRepository::mark($id, MailSendsRepository::STATUS_SKIPPED, t('mail.send.skipped_recipient'));
            return ['id' => $id, 'to' => $to, 'status' => 'skipped', 'reason' => 'invalid_recipient'];
        }

        $transport = self::transportForRow($row);
        if (empty($transport['configured'])) {
            MailSendsRepository::mark($id, MailSendsRepository::STATUS_ERROR, t('mail.err.not_configured'), t('mail.err.not_configured'));
            return ['id' => $id, 'to' => $to, 'status' => 'error', 'reason' => t('mail.err.not_configured')];
        }

        $from = trim((string)($row['FROM_ADDR'] ?? ''));
        if ($from === '') {
            $from = (string)$transport['from_default'];
        }
        $replyTo = trim((string)($row['REPLY_TO'] ?? ''));
        if ($replyTo === '') {
            $replyTo = (string)$transport['reply_to_default'];
        }
        $fromName = (string)$transport['from_name'];

        try {
            $res = SmtpClient::send([
                'host' => (string)$transport['host'],
                'port' => (int)$transport['port'],
                'encryption' => (string)$transport['encryption'],
                'user' => (string)$transport['user'],
                'pass' => (string)$transport['pass'],
                'from' => $from,
                'from_name' => $fromName,
                'reply_to' => $replyTo,
                'to' => $to,
                'to_name' => (string)($row['TO_NAME'] ?? ''),
                'subject' => (string)($row['SUBJECT'] ?? ''),
                'text' => (string)($row['BODY_TEXT'] ?? ''),
                'html' => (string)($row['BODY_HTML'] ?? ''),
            ]);
        } catch (Throwable $e) {
            $res = ['ok' => false, 'error' => $e->getMessage(), 'message_id' => ''];
        }

        if (!empty($res['ok'])) {
            $messageId = (string)($res['message_id'] ?? '');
            MailSendsRepository::mark(
                $id,
                MailSendsRepository::STATUS_SENT,
                t('mail.send.sent') . ($messageId !== '' ? ' ' . $messageId : ''),
                '',
                $messageId
            );
            $fresh = MailSendsRepository::find($id) ?? $row;
            $crmLog = ['id' => 0, 'duplicate' => false, 'skipped' => true, 'reason' => ''];
            if (class_exists(MailCrmBridge::class, false)) {
                $crmLog = MailCrmBridge::logOutboundAfterSend($fresh, $messageId);
            }
            EventBus::emit('mail.send.completed', [
                'send_id' => $id,
                'to' => $to,
                'subject' => (string)($row['SUBJECT'] ?? ''),
                'message_id' => $messageId,
                'crm_communication_id' => (int)($crmLog['id'] ?? 0),
                'crm_logged' => empty($crmLog['skipped']),
                'crm_duplicate' => !empty($crmLog['duplicate']),
            ]);
            return [
                'id' => $id,
                'to' => $to,
                'status' => 'sent',
                'message_id' => $messageId,
                'crm_communication_id' => (int)($crmLog['id'] ?? 0),
            ];
        }
        $err = (string)($res['error'] ?? '');
        if ($err === '') {
            $err = t('mail.send.err_send');
        }
        MailSendsRepository::mark($id, MailSendsRepository::STATUS_ERROR, t('mail.send.err_send'), $err);
        return ['id' => $id, 'to' => $to, 'status' => 'error', 'reason' => $err];
    }
}
