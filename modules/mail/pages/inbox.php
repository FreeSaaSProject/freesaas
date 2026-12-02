<?php
declare(strict_types=1);

if (!MailAccess::canInbox()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$path = '/mail/inbox';
$listId = 'mail_inbox';
$q = trim((string)($_GET['q'] ?? ''));
$seenRaw = $_GET['seen'] ?? '';
$seen = $seenRaw === '' ? null : ((int)$seenRaw ? 1 : 0);
$accountId = max(0, (int)($_GET['account_id'] ?? 0));
$employeeId = max(0, (int)($_GET['employee_id'] ?? 0));
$scope = MailAccess::listScope();
$isManager = !empty($scope['manager']);

$filters = array_filter([
    'q' => $q !== '' ? $q : null,
    'seen' => $seenRaw !== '' ? (string)$seenRaw : null,
    'account_id' => $accountId > 0 ? $accountId : null,
    'employee_id' => $isManager && $employeeId > 0 ? $employeeId : null,
], static fn ($v) => $v !== null && $v !== '');

BulkActions::tryHandle($listId, $path, $filters);

$opts = [
    'q' => $q,
    'seen' => $seen,
    'limit' => 50,
    'offset' => 0,
];
if ($accountId > 0) {
    $opts['account_id'] = $accountId;
}
if ($isManager) {
    if ($employeeId > 0) {
        $opts['employee_id'] = $employeeId;
    }
} else {
    $opts['employee_id'] = (int)($scope['employee_id'] ?? 0);
}

$result = MailMessagesRepository::list($opts);
$items = [];
foreach ($result['items'] as $row) {
    $items[] = MailMessagesRepository::publicRow($row, false);
}

$employees = $isManager ? MailUi::employeeOptions() : [];
$accountScope = null;
if ($isManager) {
    $accountScope = $employeeId > 0 ? $employeeId : null;
} else {
    $ownEid = (int)($scope['employee_id'] ?? 0);
    $accountScope = $ownEid > 0 ? $ownEid : null;
}
$accounts = MailUi::accountOptions($accountScope);
$employeeNames = MailUi::employeeNamesById();
$accountNames = MailUi::accountNamesById();

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $items,
        'filters' => [
            'q' => $q,
            'seen' => $seenRaw,
            'account_id' => $accountId,
            'employee_id' => $employeeId,
        ],
    ]);
}

$bulkFlash = BulkActions::consumeFlash();

View::render('inbox', [
    'title' => t('mail.inbox.title'),
    'path' => $path,
    'listId' => $listId,
    'actionUrl' => $path,
    'items' => $items,
    'total' => $result['total'],
    'q' => $q,
    'seen' => $seenRaw,
    'accountId' => $accountId,
    'employeeId' => $employeeId,
    'accounts' => $accounts,
    'employees' => $employees,
    'accountNames' => $accountNames,
    'employeeNames' => $employeeNames,
    'isManager' => $isManager,
    'bulkFlash' => $bulkFlash,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.inbox'), 'current' => true],
    ]),
], 'layout', 'mail');
