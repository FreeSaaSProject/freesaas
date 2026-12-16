<?php
declare(strict_types=1);

if (!MailAccess::canInbox()) {
    http_response_code(403);
    echo t('core.common.forbidden');
    return;
}

$id = (int)Router::param('id');
$row = MailMessagesRepository::find($id);
if ($row === null) {
    http_response_code(404);
    echo t('mail.err.message_not_found');
    return;
}
if (!MailAccess::canAccessEmployeeRow((int)($row['EMPLOYEE_ID'] ?? 0))) {
    http_response_code(403);
    echo t('mail.err.draft_forbidden');
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'mark_seen') {
        MailMessagesRepository::markSeen($id, true);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'seen' => true]);
        }
        flash_set('ok', t('mail.inbox.flash.seen'));
        redirect('/mail/inbox/' . $id);
    }
    if ($action === 'delete') {
        $scope = MailAccess::bulkEmployeeIds();
        MailMessagesRepository::deleteByIds([$id], $scope);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'deleted' => true]);
        }
        flash_set('ok', t('mail.inbox.flash.deleted'));
        redirect('/mail/inbox');
    }
}

if ((int)$row['SEEN'] !== 1) {
    MailMessagesRepository::markSeen($id, true);
    $row = MailMessagesRepository::find($id) ?? $row;
}

$pub = MailMessagesRepository::publicRow($row, true);
$accountId = (int)$row['ACCOUNT_ID'];
$neighbors = MailMessagesRepository::neighbors($accountId, $id, (int)$row['RECEIVED_AT']);
$thread = MailMessagesRepository::threadBySubject($accountId, (string)$row['SUBJECT'], 40);
$accountNames = MailUi::accountNamesById();
$accountLabel = (string)($accountNames[$accountId] ?? '');

// Other modules (e.g. crm «Create CRM lead») append toolbar links: {label, href, kind}.
$actionsPayload = EventBus::emit('mail.inbox.message_actions', ['message' => $pub, 'actions' => []]);
$messageActions = [];
foreach (is_array($actionsPayload['actions'] ?? null) ? $actionsPayload['actions'] : [] as $act) {
    if (is_array($act) && (string)($act['label'] ?? '') !== '' && (string)($act['href'] ?? '') !== '') {
        $messageActions[] = $act;
    }
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'message' => $pub,
        'neighbors' => [
            'prev_id' => is_array($neighbors['prev'] ?? null) ? (int)$neighbors['prev']['ID'] : null,
            'next_id' => is_array($neighbors['next'] ?? null) ? (int)$neighbors['next']['ID'] : null,
        ],
        'thread_ids' => array_map(static fn(array $t): int => (int)$t['ID'], $thread),
    ]);
}

View::render('inbox_message', [
    'title' => t('mail.inbox.message_title', ['id' => (string)$id]),
    'message' => $pub,
    'neighbors' => $neighbors,
    'thread' => $thread,
    'accountLabel' => $accountLabel,
    'messageActions' => $messageActions,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.inbox'), 'href' => '/mail/inbox'],
        ['label' => '#' . $id, 'current' => true],
    ]),
], 'layout', 'mail');
