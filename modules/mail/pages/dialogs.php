<?php
declare(strict_types=1);

if (!MailDialogs::canUse()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$path = '/mail/dialogs';
$q = trim((string)($_GET['q'] ?? ''));
$employeeId = max(0, (int)($_GET['employee_id'] ?? 0));
$isManager = MailAccess::isManager();
$opts = [
    'q' => $q,
    'limit' => 80,
];
if ($isManager && $employeeId > 0) {
    $opts['employee_id'] = $employeeId;
}

$result = MailDialogs::listPeers($opts);
$employees = $isManager ? MailUi::employeeOptions() : [];

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $result['items'],
        'filters' => [
            'q' => $q,
            'employee_id' => $employeeId,
        ],
    ]);
}

View::render('dialogs', [
    'title' => t('mail.dialogs.title'),
    'path' => $path,
    'items' => $result['items'],
    'total' => $result['total'],
    'q' => $q,
    'employeeId' => $employeeId,
    'employees' => $employees,
    'isManager' => $isManager,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.dialogs'), 'current' => true],
    ]),
], 'layout', 'mail');
