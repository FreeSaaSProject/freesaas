<?php
declare(strict_types=1);

if (!MailAccess::canDraft()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$path = '/mail/drafts';
$status = trim((string)($_GET['status'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$scope = MailAccess::listScope();
$opts = [
    'status' => $status,
    'q' => $q,
    'limit' => 50,
    'offset' => 0,
];
if (!$scope['manager']) {
    $opts['employee_id'] = (int)($scope['employee_id'] ?? 0);
    if ($opts['employee_id'] < 1) {
        $opts['user_id'] = (int)Auth::userId();
        unset($opts['employee_id']);
    }
}

$result = MailDraftsRepository::list($opts);
$items = [];
foreach ($result['items'] as $row) {
    $items[] = MailDraftsRepository::publicRow($row);
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $items,
    ]);
}

View::render('drafts', [
    'title' => t('mail.drafts.title'),
    'path' => $path,
    'items' => $items,
    'total' => $result['total'],
    'status' => $status,
    'q' => $q,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.drafts'), 'current' => true],
    ]),
], 'layout', 'mail');
