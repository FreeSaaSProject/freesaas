<?php
declare(strict_types=1);

if (!MailAccess::canInbox()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$path = '/mail/inbox';
$q = trim((string)($_GET['q'] ?? ''));
$seenRaw = $_GET['seen'] ?? '';
$seen = $seenRaw === '' ? null : ((int)$seenRaw ? 1 : 0);
$scope = MailAccess::listScope();
$opts = [
    'q' => $q,
    'seen' => $seen,
    'limit' => 50,
    'offset' => 0,
];
if (!$scope['manager']) {
    $opts['employee_id'] = (int)($scope['employee_id'] ?? 0);
}

$result = MailMessagesRepository::list($opts);
$items = [];
foreach ($result['items'] as $row) {
    $items[] = MailMessagesRepository::publicRow($row, false);
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $items,
    ]);
}

View::render('inbox', [
    'title' => t('mail.inbox.title'),
    'path' => $path,
    'items' => $items,
    'total' => $result['total'],
    'q' => $q,
    'seen' => $seenRaw,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.inbox'), 'current' => true],
    ]),
], 'layout', 'mail');
