<?php
declare(strict_types=1);

$flashOk = '';
$flashErr = '';
$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        AiEmpOps::requireManage();
        $in = AiEmpOps::input();
        if ((string)($in['action'] ?? '') === 'approval_decide') {
            $decided = AiEmpApprovals::decide(
                AiEmpSupport::int($in['approval_id'] ?? 0, 0, PHP_INT_MAX, 0),
                (string)($in['decision'] ?? ''),
                AiEmpSupport::str($in['note'] ?? '', 500),
                (int)Auth::userId()
            );
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'approval_id' => (int)($decided['ID'] ?? 0), 'status' => (string)($decided['STATUS'] ?? '')]);
                return;
            }
            redirect('/ai-employees?decided=1');
            return;
        }
        if ($wantsJson) {
            AgentHttp::error('action_invalid', 400, ['error_code' => 'action_invalid']);
            return;
        }
        redirect('/ai-employees');
        return;
    } catch (AiEmpException $e) {
        if ($wantsJson) {
            AgentHttp::error($e->codeName, $e->http, ['error_code' => $e->codeName]);
            return;
        }
        $flashErr = t('ai_employees.err.generic', ['code' => $e->codeName]);
    }
}

if ($wantsJson) {
    $res = AiEmpEmployees::list([
        'q' => trim((string)($_GET['q'] ?? '')),
        'status' => trim((string)($_GET['status'] ?? '')),
        'limit' => 100,
    ]);
    $items = [];
    foreach ($res['items'] as $row) {
        $items[] = [
            'id' => (int)$row['ID'],
            'uid' => (string)$row['UID'],
            'name' => (string)($row['user_name'] ?? ''),
            'role_title' => (string)$row['ROLE_TITLE'],
            'status' => (string)$row['STATUS'],
            'manager_user_id' => (int)$row['MANAGER_USER_ID'],
            'last_active_at' => (int)$row['LAST_ACTIVE_AT'],
        ];
    }
    $pendingJson = [];
    foreach (AiEmpApprovals::pendingAll(100) as $a) {
        $pendingJson[] = [
            'approval_id' => (int)$a['ID'],
            'employee_id' => (int)$a['EMPLOYEE_ID'],
            'employee_name' => (string)($a['employee_name'] ?? ''),
            'category' => (string)$a['CATEGORY'],
            'title' => (string)$a['TITLE'],
            'summary' => AiEmpSupport::str((string)$a['SUMMARY_MD'], 600),
            'created_at' => (int)$a['CREATED_AT'],
        ];
    }
    AgentHttp::emit(['ok' => true, 'total' => (int)$res['total'], 'items' => $items, 'pending_approvals' => $pendingJson]);
    return;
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
