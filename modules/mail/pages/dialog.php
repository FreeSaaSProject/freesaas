<?php
declare(strict_types=1);

if (!MailDialogs::canUse()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$key = (string)Router::param('key');
$peer = MailDialogs::peerFromKey($key);
if ($peer === '') {
    http_response_code(404);
    echo t('mail.err.dialog_not_found');
    return;
}

$employeeId = max(0, (int)($_GET['employee_id'] ?? 0));
$isManager = MailAccess::isManager();
$opts = ['limit' => 100];
if ($isManager && $employeeId > 0) {
    $opts['employee_id'] = $employeeId;
}

$dialog = MailDialogs::timeline($peer, $opts);
if ($dialog === null) {
    http_response_code(404);
    echo t('mail.err.dialog_not_found');
    return;
}

$clientName = '';
$clientId = (int)($dialog['client_id'] ?? 0);
if ($clientId > 0 && class_exists('ClientsRepository', false)) {
    $c = ClientsRepository::find($clientId);
    if (is_array($c)) {
        $clientName = trim((string)($c['name'] ?? ''));
    }
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'dialog' => $dialog,
        'client_name' => $clientName,
    ]);
}

$label = trim((string)($dialog['name'] ?? ''));
if ($label === '') {
    $label = $peer;
}

View::render('dialog', [
    'title' => t('mail.dialog.title', ['peer' => $label]),
    'dialog' => $dialog,
    'clientId' => $clientId,
    'clientName' => $clientName,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.dialogs'), 'href' => '/mail/dialogs'],
        ['label' => $label, 'current' => true],
    ]),
], 'layout', 'mail');
