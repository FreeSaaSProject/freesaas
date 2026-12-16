<?php
declare(strict_types=1);

/**
 * Create a draft from query (CRM/client/project channel strip, etc.) and open the editor.
 * GET /mail/drafts/new?to=&to_name=&subject=&deal_id=&company_id=&client_id=&project_id=&ret=
 */
if (!MailAccess::canDraft()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$to = trim((string)($_GET['to'] ?? ''));
$toName = trim((string)($_GET['to_name'] ?? ''));
$subject = trim((string)($_GET['subject'] ?? ''));
$dealId = max(0, (int)($_GET['deal_id'] ?? 0));
$companyId = max(0, (int)($_GET['company_id'] ?? 0));
$clientId = max(0, (int)($_GET['client_id'] ?? 0));
$projectId = max(0, (int)($_GET['project_id'] ?? 0));
$ret = trim((string)($_GET['ret'] ?? ''));
if ($ret === '' || !str_starts_with($ret, '/')) {
    $ret = '';
}
$fallback = $ret !== '' ? $ret
    : ($dealId > 0 ? '/crm/deals/' . $dealId
    : ($companyId > 0 ? '/crm/companies/' . $companyId
    : ($clientId > 0 ? '/clients/' . $clientId
    : ($projectId > 0 ? '/projects/' . $projectId : '/mail/drafts'))));

$hasContext = $dealId > 0 || $companyId > 0 || $clientId > 0 || $projectId > 0;
if ($to === '' && !$hasContext) {
    flash_set('error', t('mail.err.recipient'));
    redirect($fallback);
}

if ($subject === '') {
    if ($dealId > 0) {
        $subject = t('mail.draft.compose_subject_deal', ['id' => (string)$dealId]);
    } elseif ($companyId > 0) {
        $subject = t('mail.draft.compose_subject_company', ['id' => (string)$companyId]);
    } elseif ($clientId > 0) {
        $subject = t('mail.draft.compose_subject_client', ['id' => (string)$clientId]);
    } elseif ($projectId > 0) {
        $subject = t('mail.draft.compose_subject_project', ['id' => (string)$projectId]);
    } else {
        $subject = t('mail.draft.compose_subject_default');
    }
}

$eid = MailAccess::currentEmployeeId();
try {
    $meta = [];
    if ($projectId > 0) {
        $meta['project_id'] = $projectId;
    }
    $draft = MailDrafts::create([
        'to' => $to !== '' ? $to : '',
        'to_name' => $toName,
        'subject' => $subject,
        'text' => t('mail.draft.compose_body_stub'),
        'user_id' => (int)Auth::userId(),
        'employee_id' => $eid,
        'deal_id' => $dealId,
        'company_id' => $companyId,
        'client_id' => $clientId,
        'touch_kind' => 'initiative',
        'meta' => $meta,
    ]);
    $id = (int)($draft['id'] ?? 0);
    if ($id < 1) {
        throw new RuntimeException(t('mail.err.draft_not_found'));
    }
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit(['ok' => true, 'draft' => $draft, 'open_url' => '/mail/drafts/' . $id]);
        return;
    }
    flash_set('ok', t('mail.draft.flash.created'));
    redirect('/mail/drafts/' . $id);
} catch (Throwable $e) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error($e->getMessage(), 400);
        return;
    }
    flash_set('error', $e->getMessage());
    redirect($fallback);
}
