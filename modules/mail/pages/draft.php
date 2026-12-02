<?php
declare(strict_types=1);

if (!MailAccess::canDraft()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$id = (int)Router::param('id');
$row = MailDraftsRepository::find($id);
if ($row === null) {
    http_response_code(404);
    echo t('mail.err.draft_not_found');
    return;
}
$manager = MailAccess::isManager();
$eid = MailAccess::currentEmployeeId();
if (!$manager && $eid > 0 && (int)$row['EMPLOYEE_ID'] !== $eid) {
    http_response_code(403);
    echo t('mail.err.draft_forbidden');
    return;
}
if (!$manager && $eid < 1 && (int)$row['USER_ID'] !== (int)Auth::userId()) {
    http_response_code(403);
    echo t('mail.err.draft_forbidden');
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'discard') {
            MailDrafts::discard($id, $eid, $manager);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'action' => 'discard', 'id' => $id]);
            }
            flash_set('ok', t('mail.draft.flash.discarded'));
            redirect('/mail/drafts');
        }
        if ($action === 'submit' && $eid > 0) {
            $res = MailDrafts::submit($id, $eid, (string)($_POST['idempotency_key'] ?? ''));
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'action' => 'submit'] + $res);
            }
            flash_set('ok', t('mail.draft.flash.submitted'));
            redirect('/mail/drafts/' . $id);
        }
        if ($action === 'save' && (string)$row['STATUS'] === MailDraftsRepository::STATUS_DRAFT) {
            MailDrafts::update($id, [
                'to' => (string)($_POST['to'] ?? ''),
                'to_name' => (string)($_POST['to_name'] ?? ''),
                'cc' => (string)($_POST['cc'] ?? ''),
                'subject' => (string)($_POST['subject'] ?? ''),
                'text' => (string)($_POST['text'] ?? ''),
                'html' => (string)($_POST['html'] ?? ''),
            ], $eid, $manager);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'action' => 'save', 'id' => $id]);
            }
            flash_set('ok', t('mail.draft.flash.saved'));
            redirect('/mail/drafts/' . $id);
        }
    } catch (Throwable $e) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error($e->getMessage(), 400);
        }
        flash_set('error', $e->getMessage());
        redirect('/mail/drafts/' . $id);
    }
}

$row = MailDraftsRepository::find($id) ?? $row;
$pub = MailDraftsRepository::publicRow($row);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'draft' => $pub]);
}

$employeeNames = MailUi::employeeNamesById();
$employeeLabel = '';
$draftEid = (int)($pub['employee_id'] ?? 0);
if ($draftEid > 0) {
    $employeeLabel = (string)($employeeNames[$draftEid] ?? ('#' . $draftEid));
}

View::render('draft', [
    'title' => t('mail.draft.title', ['id' => (string)$id]),
    'draft' => $pub,
    'row' => $row,
    'can_submit' => $eid > 0 && (string)$row['STATUS'] === MailDraftsRepository::STATUS_DRAFT,
    'can_edit' => (string)$row['STATUS'] === MailDraftsRepository::STATUS_DRAFT,
    'employeeLabel' => $employeeLabel,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.drafts'), 'href' => '/mail/drafts'],
        ['label' => '#' . $id, 'current' => true],
    ]),
], 'layout', 'mail');

