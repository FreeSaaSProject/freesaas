<?php
declare(strict_types=1);

/**
 * Draft lifecycle: create many → submit for outreach approval → enqueue SMTP on approve.
 */
final class MailDrafts
{
    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function create(array $data): array
    {
        $id = MailDraftsRepository::create($data);
        $row = MailDraftsRepository::find($id);
        return MailDraftsRepository::publicRow($row ?? ['ID' => $id]);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function update(int $id, array $data, int $actorEmployeeId = 0, bool $manager = false): array
    {
        $row = self::requireAccess($id, $actorEmployeeId, $manager);
        MailDraftsRepository::update((int)$row['ID'], $data);
        return MailDraftsRepository::publicRow(MailDraftsRepository::find((int)$row['ID']) ?? $row);
    }

    /** @return array<string,mixed> */
    public static function discard(int $id, int $actorEmployeeId = 0, bool $manager = false): array
    {
        $row = self::requireAccess($id, $actorEmployeeId, $manager);
        if (!in_array((string)$row['STATUS'], [MailDraftsRepository::STATUS_DRAFT, MailDraftsRepository::STATUS_REJECTED], true)) {
            throw new RuntimeException(t('mail.err.draft_locked'));
        }
        MailDraftsRepository::setStatus((int)$row['ID'], MailDraftsRepository::STATUS_DISCARDED);
        return MailDraftsRepository::publicRow(MailDraftsRepository::find((int)$row['ID']) ?? $row);
    }

    /**
     * Submit draft: with ai_employees → outreach approval; without → enqueue SMTP directly.
     *
     * @return array{draft:array<string,mixed>,approval:array<string,mixed>,duplicate:bool}
     */
    public static function submit(int $id, int $employeeId, string $idempotencyKey = ''): array
    {
        $row = self::requireAccess($id, $employeeId, false);
        if ((string)$row['STATUS'] !== MailDraftsRepository::STATUS_DRAFT) {
            throw new RuntimeException(t('mail.err.draft_locked'));
        }
        if (!class_exists('AiEmpEmployees', false) || !class_exists('AiEmpApprovals', false)) {
            return self::enqueueDirect($row);
        }
        $emp = $employeeId > 0 ? AiEmpEmployees::find($employeeId) : null;
        if ($emp === null) {
            // Staff drafts without an AI card: send without approval gate.
            return self::enqueueDirect($row);
        }
        $idem = trim($idempotencyKey);
        if ($idem === '') {
            $idem = 'mail-draft-' . (int)$row['ID'];
        }
        $path = EntityLinks::path('mail', 'draft', (int)$row['ID']) ?? ('/mail/drafts/' . (int)$row['ID']);
        $open = EntityLinks::absolutize($path);
        $summary = "To: " . (string)$row['TO_ADDR'] . "\nSubject: " . (string)$row['SUBJECT']
            . "\n\n" . mb_substr(trim((string)($row['BODY_TEXT'] ?? '')), 0, 800)
            . ($open !== '' ? "\n\n" . $open : '');
        $req = AiEmpApprovals::request($emp, [
            'category' => 'outreach',
            'title' => t('mail.draft.approval_title', ['subject' => (string)$row['SUBJECT']]),
            'summary_md' => $summary,
            'idempotency_key' => $idem,
            'payload' => [
                'kind' => 'mail_draft',
                'draft_id' => (int)$row['ID'],
            ],
            'entity_type' => 'mail_draft',
            'entity_id' => (int)$row['ID'],
        ]);
        $approval = is_array($req['approval'] ?? null) ? $req['approval'] : [];
        $approvalId = (int)($approval['ID'] ?? $approval['id'] ?? 0);
        $dup = !empty($req['duplicate']);
        if (!$dup && $approvalId > 0) {
            MailDraftsRepository::setStatus((int)$row['ID'], MailDraftsRepository::STATUS_PENDING, [
                'approval_id' => $approvalId,
            ]);
        } elseif ($dup && $approvalId > 0 && (string)$row['STATUS'] === MailDraftsRepository::STATUS_DRAFT) {
            MailDraftsRepository::setStatus((int)$row['ID'], MailDraftsRepository::STATUS_PENDING, [
                'approval_id' => $approvalId,
            ]);
        }
        $fresh = MailDraftsRepository::find((int)$row['ID']) ?? $row;
        return [
            'draft' => MailDraftsRepository::publicRow($fresh),
            'approval' => $approval,
            'duplicate' => $dup,
        ];
    }

    /**
     * Enqueue SMTP immediately (no AI approval). Used when ai_employees is off.
     *
     * @param array<string,mixed> $row
     * @return array{draft:array<string,mixed>,approval:array<string,mixed>,duplicate:bool}
     */
    private static function enqueueDirect(array $row): array
    {
        $draftId = (int)$row['ID'];
        $from = '';
        $accountId = (int)$row['ACCOUNT_ID'];
        if ($accountId > 0) {
            $acc = MailAccountsRepository::find($accountId);
            if ($acc !== null) {
                $from = trim((string)$acc['FROM_EMAIL']);
                if ($from === '') {
                    $from = trim((string)($acc['SMTP_USER'] ?? $acc['IMAP_USER'] ?? ''));
                }
            }
        }
        $crm = MailCrmBridge::crmContextFromDraftRow($row);
        $sendId = MailSend::enqueue([
            'to' => (string)$row['TO_ADDR'],
            'to_name' => (string)$row['TO_NAME'],
            'subject' => (string)$row['SUBJECT'],
            'text' => (string)($row['BODY_TEXT'] ?? ''),
            'html' => (string)($row['BODY_HTML'] ?? ''),
            'from' => $from,
            'reply_to' => $from,
            'account_id' => $accountId,
            'client_id' => $crm['client_id'] > 0 ? $crm['client_id'] : (int)$row['CLIENT_ID'],
            'id_operator' => (int)$row['USER_ID'],
            'dedupe_key' => 'draft-' . $draftId,
            'meta' => MailCrmBridge::sendMetaFromDraft($row, [
                'source' => 'mail_draft',
                'draft_id' => $draftId,
                'direct' => true,
                'account_id' => $accountId,
            ]),
        ]);
        MailDraftsRepository::setStatus($draftId, MailDraftsRepository::STATUS_SENT, [
            'send_id' => $sendId,
        ]);
        $fresh = MailDraftsRepository::find($draftId) ?? $row;
        return [
            'draft' => MailDraftsRepository::publicRow($fresh),
            'approval' => [],
            'duplicate' => false,
        ];
    }

    /** EventBus: ai_employees.approval.decided → enqueue or reject draft. @param mixed $payload @return mixed */
    public static function onApprovalDecided($payload)
    {
        if (!is_array($payload) || !MailDraftsRepository::tableReady()) {
            return $payload;
        }
        $approvalId = (int)($payload['approval_id'] ?? 0);
        if ($approvalId < 1 || !class_exists('AiEmpApprovals', false)) {
            return $payload;
        }
        $approval = AiEmpApprovals::find($approvalId);
        if ($approval === null || (string)($approval['CATEGORY'] ?? '') !== 'outreach') {
            return $payload;
        }
        $decoded = json_decode((string)($approval['PAYLOAD_JSON'] ?? ''), true);
        $payloadData = is_array($decoded) ? $decoded : [];
        if (($payloadData['kind'] ?? '') !== 'mail_draft') {
            return $payload;
        }
        $draftId = (int)($payloadData['draft_id'] ?? 0);
        $draft = MailDraftsRepository::find($draftId);
        if ($draft === null) {
            return $payload;
        }
        $status = (string)($payload['status'] ?? '');
        if ($status === 'rejected') {
            MailDraftsRepository::setStatus($draftId, MailDraftsRepository::STATUS_REJECTED);
            return $payload;
        }
        if ($status !== 'approved') {
            return $payload;
        }
        try {
            $from = '';
            $replyTo = '';
            $accountId = (int)$draft['ACCOUNT_ID'];
            if ($accountId > 0) {
                $acc = MailAccountsRepository::find($accountId);
                if ($acc !== null) {
                    $from = trim((string)$acc['FROM_EMAIL']);
                    if ($from === '') {
                        $from = trim((string)($acc['SMTP_USER'] ?? $acc['IMAP_USER'] ?? ''));
                    }
                    $replyTo = $from;
                }
            }
            // Already enqueued for this approval (re-delivery / worker restart).
            if ((string)$draft['STATUS'] === MailDraftsRepository::STATUS_SENT
                && (int)$draft['SEND_ID'] > 0
            ) {
                return $payload;
            }
            $crm = MailCrmBridge::crmContextFromDraftRow($draft);
            $sendId = MailSend::enqueue([
                'to' => (string)$draft['TO_ADDR'],
                'to_name' => (string)$draft['TO_NAME'],
                'subject' => (string)$draft['SUBJECT'],
                'text' => (string)($draft['BODY_TEXT'] ?? ''),
                'html' => (string)($draft['BODY_HTML'] ?? ''),
                'from' => $from,
                'reply_to' => $replyTo,
                'account_id' => $accountId,
                'client_id' => $crm['client_id'] > 0 ? $crm['client_id'] : (int)$draft['CLIENT_ID'],
                'id_operator' => (int)$draft['USER_ID'],
                'dedupe_key' => 'draft-' . $draftId,
                'meta' => MailCrmBridge::sendMetaFromDraft($draft, [
                    'account_id' => $accountId,
                    'source' => 'mail_draft',
                    'draft_id' => $draftId,
                    'approval_id' => $approvalId,
                    'employee_id' => (int)$draft['EMPLOYEE_ID'],
                ]),
            ]);
            MailDraftsRepository::setStatus($draftId, MailDraftsRepository::STATUS_SENT, [
                'send_id' => $sendId,
                'approval_id' => $approvalId,
            ]);
        } catch (Throwable $e) {
            MailDraftsRepository::setStatus($draftId, MailDraftsRepository::STATUS_APPROVED, [
                'approval_id' => $approvalId,
                'meta' => ['enqueue_error' => $e->getMessage()],
            ]);
            error_log('[mail] draft enqueue after approval: ' . $e->getMessage());
        }
        return $payload;
    }

    /** @return array<string,mixed> */
    private static function requireAccess(int $id, int $actorEmployeeId, bool $manager): array
    {
        $row = MailDraftsRepository::find($id);
        if ($row === null) {
            throw new InvalidArgumentException(t('mail.err.draft_not_found'));
        }
        if ($manager || MailAccess::canAccessDraftRow($row)) {
            return $row;
        }
        // Backward-compatible: actorEmployeeId match when session owner helper unavailable.
        if ($actorEmployeeId > 0 && (int)$row['EMPLOYEE_ID'] === $actorEmployeeId) {
            return $row;
        }
        throw new RuntimeException(t('mail.err.draft_forbidden'));
    }
}
