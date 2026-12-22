<?php
declare(strict_types=1);

if (!MailUi::canViewSends()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$id = (int)Router::param('id');
$row = MailSendsRepository::find($id);
if ($row === null) {
    http_response_code(404);
    echo t('mail.err.send_not_found');
    return;
}

// Row-level scope: draft-only staff may only open their own sends (same 404 as a missing row).
if (!MailUi::canAccessSendRow($row)) {
    http_response_code(404);
    echo t('mail.err.send_not_found');
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!MailUi::canManageSends()) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error(t('core.common.forbidden'), 403);
        }
        http_response_code(403);
        echo t('core.common.forbidden');
        return;
    }
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'delete') {
        MailSendsRepository::deleteByIds([$id]);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'deleted' => true]);
        }
        flash_set('ok', t('mail.sends.flash.deleted'));
        redirect('/mail/sends');
    }
    if ($action === 'requeue') {
        $n = MailSendsRepository::requeueErrorsByIds([$id]);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => $n > 0, 'id' => $id, 'requeued' => $n > 0]);
        }
        if ($n > 0) {
            flash_set('ok', t('mail.sends.flash.requeued'));
        } else {
            flash_set('err', t('mail.bulk.err.not_error'));
        }
        redirect('/mail/sends/' . $id);
    }
}

$operatorId = (int)($row['ID_OPERATOR'] ?? 0);
$operatorName = '';
if ($operatorId > 0 && class_exists('UsersRepository', false)) {
    $u = UsersRepository::find($operatorId);
    if (is_array($u)) {
        $operatorName = trim((string)($u['name'] ?? $u['login'] ?? ''));
    }
}
if ($operatorName === '' && $operatorId > 0) {
    $operatorName = '#' . $operatorId;
}

$draftId = 0;
$dedupe = (string)($row['DEDUPE_KEY'] ?? '');
if (preg_match('/^draft-(\d+)$/', $dedupe, $m)) {
    $draftId = (int)$m[1];
}

$item = [
    'id' => (int)$row['ID'],
    'status' => (int)$row['STATUS'],
    'to' => (string)($row['TO_ADDR'] ?? ''),
    'to_name' => (string)($row['TO_NAME'] ?? ''),
    'from' => (string)($row['FROM_ADDR'] ?? ''),
    'reply_to' => (string)($row['REPLY_TO'] ?? ''),
    'subject' => (string)($row['SUBJECT'] ?? ''),
    'text' => (string)($row['BODY_TEXT'] ?? ''),
    'html' => (string)($row['BODY_HTML'] ?? ''),
    'dtcreate' => (int)($row['DTCREATE'] ?? 0),
    'dtsend' => (int)($row['DTSEND'] ?? 0),
    'error' => (string)($row['ERROR'] ?? ''),
    'status_descr' => (string)($row['STATUS_DESCR'] ?? ''),
    'operator_id' => $operatorId,
    'operator_name' => $operatorName,
    'draft_id' => $draftId,
    'client_id' => (int)($row['CLIENT_ID'] ?? 0),
];

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'send' => $item]);
}

View::render('send', [
    'title' => t('mail.send.title', ['id' => (string)$id]),
    'item' => $item,
    'mailTab' => 'sends',
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.sends'), 'href' => '/mail/sends'],
        ['label' => '#' . $id, 'current' => true],
    ]),
], 'layout', 'mail');
