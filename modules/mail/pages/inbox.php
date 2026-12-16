<?php
declare(strict_types=1);

if (!MailAccess::canInbox()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$path = '/mail/inbox';
$listId = 'mail_inbox';
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'imap_poll') {
        try {
            $aid = max(0, (int)($_POST['account_id'] ?? 0));
            $canManage = MailAccess::isManager();
            $visible = MailAccess::isManager() ? null : MailAccess::visibleEmployeeIds();
            if ($aid > 0) {
                $acc = MailAccountsRepository::find($aid);
                if ($acc === null) {
                    throw new InvalidArgumentException(t('mail.err.account_not_found'));
                }
                $accEid = (int)($acc['EMPLOYEE_ID'] ?? 0);
                if ($visible !== null && !in_array($accEid, $visible, true)) {
                    throw new RuntimeException(t('core.common.forbidden'));
                }
                $pollResult = MailImapPoll::pollOne($acc);
            } else {
                if ($canManage) {
                    $pollResult = MailImapPoll::run(20);
                } else {
                    $inserted = 0;
                    $errors = 0;
                    foreach (MailAccountsRepository::listEnabledForPoll() as $accRow) {
                        $accEid = (int)($accRow['EMPLOYEE_ID'] ?? 0);
                        if ($visible !== null && !in_array($accEid, $visible, true)) {
                            continue;
                        }
                        $one = MailImapPoll::pollOne($accRow);
                        $inserted += (int)($one['inserted'] ?? 0);
                        $errors += (int)($one['errors'] ?? 0);
                    }
                    $pollResult = ['ok' => true, 'inserted' => $inserted, 'errors' => $errors];
                }
            }
            if (!empty($pollResult['ok'])) {
                $message = t('mail.settings.imap_poll_ok', [
                    'inserted' => (string)(int)($pollResult['inserted'] ?? 0),
                    'errors' => (string)(int)($pollResult['errors'] ?? 0),
                ]);
                flash_set('ok', $message);
            } else {
                throw new RuntimeException((string)($pollResult['error'] ?? $pollResult['message'] ?? t('mail.settings.imap_poll_fail')));
            }
        } catch (Throwable $e) {
            flash_set('error', $e->getMessage());
        }
        redirect($path);
        return;
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$seenRaw = $_GET['seen'] ?? '';
$seen = $seenRaw === '' ? null : ((int)$seenRaw ? 1 : 0);
$accountId = max(0, (int)($_GET['account_id'] ?? 0));
$employeeId = max(0, (int)($_GET['employee_id'] ?? 0));
$clientId = max(0, (int)($_GET['client_id'] ?? 0));
$companyId = max(0, (int)($_GET['company_id'] ?? 0));
$dealId = max(0, (int)($_GET['deal_id'] ?? 0));
$scope = MailAccess::listScope();
$isManager = !empty($scope['manager']);

$filters = array_filter([
    'q' => $q !== '' ? $q : null,
    'seen' => $seenRaw !== '' ? (string)$seenRaw : null,
    'account_id' => $accountId > 0 ? $accountId : null,
    'employee_id' => $isManager && $employeeId > 0 ? $employeeId : null,
    'client_id' => $clientId > 0 ? $clientId : null,
    'company_id' => $companyId > 0 ? $companyId : null,
    'deal_id' => $dealId > 0 ? $dealId : null,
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
    $visible = $scope['employee_ids'];
    if ($employeeId > 0 && in_array($employeeId, $visible, true)) {
        $opts['employee_ids'] = [$employeeId];
    } else {
        $opts['employee_ids'] = $visible;
    }
}

$result = MailMessagesRepository::list($opts);
$items = [];
foreach ($result['items'] as $row) {
    $items[] = MailMessagesRepository::publicRow($row, false);
}

$employees = $isManager ? MailUi::employeeOptions() : [];
$accounts = MailUi::accountOptionsForViewer($isManager ? ($employeeId > 0 ? [$employeeId] : null) : $scope['employee_ids']);
$employeeNames = MailUi::employeeNamesById();
$accountNames = MailUi::accountNamesById();
$canManageAccounts = Auth::can('mail.manage') && Auth::capability('SUPERADMIN_ACCESS');
$storage = MailStorage::report();
$providers = MailProviders::forUi();
$showConnect = $accounts === [] && $result['total'] < 1;

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $items,
        'storage' => $storage,
        'accounts_count' => count($accounts),
        'filters' => [
            'q' => $q,
            'seen' => $seenRaw,
            'account_id' => $accountId,
            'employee_id' => $employeeId,
            'client_id' => $clientId,
            'company_id' => $companyId,
            'deal_id' => $dealId,
        ],
    ]);
}

$bulkFlash = BulkActions::consumeFlash();
$flash = flash_take();
$flashOk = (is_array($flash) && ($flash['type'] ?? '') === 'ok') ? (string)($flash['message'] ?? '') : '';
$flashErr = (is_array($flash) && ($flash['type'] ?? '') === 'error') ? (string)($flash['message'] ?? '') : '';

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
    'clientId' => $clientId,
    'companyId' => $companyId,
    'dealId' => $dealId,
    'accounts' => $accounts,
    'employees' => $employees,
    'accountNames' => $accountNames,
    'employeeNames' => $employeeNames,
    'isManager' => $isManager,
    'canManageAccounts' => $canManageAccounts,
    'showConnect' => $showConnect,
    'providers' => $providers,
    'storage' => $storage,
    'flashOk' => $flashOk,
    'flashErr' => $flashErr,
    'bulkFlash' => $bulkFlash,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.inbox'), 'current' => true],
    ]),
], 'layout', 'mail');
