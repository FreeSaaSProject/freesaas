<?php
declare(strict_types=1);
$limit = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$r = SmsSendsRepository::list([
    'status' => (int)($_GET['status'] ?? 0),
    'client_id' => (int)($_GET['client_id'] ?? 0),
    'limit' => $limit,
    'offset' => ($page - 1) * $limit,
]);
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'items' => $r['items'], 'total' => $r['total']]);
}
View::render('sends', [
    'title' => t('sms.sends.title'),
    'items' => $r['items'],
    'total' => $r['total'],
    'page' => $page,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('sms.menu.sends'), 'current' => true],
    ]),
], 'layout', 'sms');
