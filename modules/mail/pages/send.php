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
