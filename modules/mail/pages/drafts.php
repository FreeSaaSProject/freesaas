<?php
declare(strict_types=1);

if (!MailAccess::canDraft()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$path = '/mail/drafts';
$listId = 'mail_drafts';
$status = trim((string)($_GET['status'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$employeeId = max(0, (int)($_GET['employee_id'] ?? 0));
$clientId = max(0, (int)($_GET['client_id'] ?? 0));
$companyId = max(0, (int)($_GET['company_id'] ?? 0));
$dealId = max(0, (int)($_GET['deal_id'] ?? 0));
$scope = MailAccess::listScope();
$isManager = !empty($scope['manager']);

$filters = array_filter([
    'status' => $status !== '' ? $status : null,
    'q' => $q !== '' ? $q : null,
    'employee_id' => $isManager && $employeeId > 0 ? $employeeId : null,
    'client_id' => $clientId > 0 ? $clientId : null,
    'company_id' => $companyId > 0 ? $companyId : null,
    'deal_id' => $dealId > 0 ? $dealId : null,
], static fn ($v) => $v !== null && $v !== '');

BulkActions::tryHandle($listId, $path, $filters);

$opts = [
    'status' => $status,
    'q' => $q,
    'limit' => 50,
    'offset' => 0,
];
if ($clientId > 0) {
    $opts['client_id'] = $clientId;
}
if ($companyId > 0) {
    $opts['company_id'] = $companyId;
}
if ($dealId > 0) {
    $opts['deal_id'] = $dealId;
}
if ($isManager) {
    if ($employeeId > 0) {
        $opts['employee_id'] = $employeeId;
    }
} else {
    $opts['staff_or'] = true;
    $opts['user_id'] = (int)$scope['user_id'];
    $opts['employee_ids'] = $scope['employee_ids'];
}

$result = MailDraftsRepository::list($opts);
$items = [];
foreach ($result['items'] as $row) {
    $items[] = MailDraftsRepository::publicRow($row);
}

$employees = $isManager ? MailUi::employeeOptions() : [];
$employeeNames = MailUi::employeeNamesById();

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $items,
        'filters' => [
            'status' => $status,
            'q' => $q,
            'employee_id' => $employeeId,
            'client_id' => $clientId,
            'company_id' => $companyId,
            'deal_id' => $dealId,
        ],
    ]);
}

$bulkFlash = BulkActions::consumeFlash();

View::render('drafts', [
    'title' => t('mail.drafts.title'),
    'path' => $path,
    'listId' => $listId,
    'actionUrl' => $path,
    'items' => $items,
    'total' => $result['total'],
    'status' => $status,
    'q' => $q,
    'employeeId' => $employeeId,
    'clientId' => $clientId,
    'companyId' => $companyId,
    'dealId' => $dealId,
    'employees' => $employees,
    'employeeNames' => $employeeNames,
    'isManager' => $isManager,
    'bulkFlash' => $bulkFlash,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.drafts'), 'current' => true],
    ]),
], 'layout', 'mail');
