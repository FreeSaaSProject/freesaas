<?php
declare(strict_types=1);

$flashOk = '';
$flashErr = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        AiEmpOps::requireManage();
        $in = AiEmpOps::input();
        if ((string)($in['action'] ?? '') === 'approval_decide') {
            AiEmpApprovals::decide(
                AiEmpSupport::int($in['approval_id'] ?? 0, 0, PHP_INT_MAX, 0),
                (string)($in['decision'] ?? ''),
                AiEmpSupport::str($in['note'] ?? '', 500),
                (int)Auth::userId()
            );
            redirect('/ai-employees?decided=1');
            return;
        }
        redirect('/ai-employees');
        return;
    } catch (AiEmpException $e) {
        $flashErr = t('ai_employees.err.generic', ['code' => $e->codeName]);
    }
}

if (isset($_GET['decided'])) {
    $flashOk = t('ai_employees.flash.decided');
}

$q = trim((string)($_GET['q'] ?? ''));
$status = trim((string)($_GET['status'] ?? ''));
$list = AiEmpEmployees::list(['q' => $q, 'status' => $status, 'limit' => 100]);

$pending = AiEmpApprovals::pendingAll(100);

View::render('list', [
    'title' => t('ai_employees.menu.list'),
    'items' => $list['items'],
    'total' => $list['total'],
    'q' => $q,
    'status' => $status,
    'pending' => $pending,
    'canManage' => Auth::can('ai_employees.manage'),
    'flashOk' => $flashOk,
    'flashErr' => $flashErr,
], 'layout', 'ai_employees');
