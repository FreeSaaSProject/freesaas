<?php
declare(strict_types=1);

$data = AdvisorCollector::build(['user_id' => (int)Auth::userId()]);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'status' => $data['status'],
        'counts' => $data['counts'],
        'items' => $data['items'],
        'hidden' => $data['hidden'],
        'snoozed' => $data['snoozed'],
        'last_recalc' => $data['recalc_ts'],
        'health' => $data['health'],
        'coverage' => $data['coverage'],
    ]);
}

View::render('index', [
    'title' => t('advisor.menu.list'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('advisor.menu.list'), 'current' => true],
    ]),
    'adv' => $data,
    'message' => mb_substr((string)($_GET['msg'] ?? ''), 0, 300),
    'error' => mb_substr((string)($_GET['err'] ?? ''), 0, 300),
    'canManage' => Auth::can('advisor.manage'),
], 'layout', 'advisor');
