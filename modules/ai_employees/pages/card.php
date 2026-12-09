<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$emp = AiEmpEmployees::find($id);
if ($emp === null) {
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('ai_employees.err.generic', ['code' => 'not_found']),
    ]);
    return;
}

$flashOk = '';
$flashErr = '';
$newToken = null;
$canManage = Auth::can('ai_employees.manage');
$wantsJson = AgentHttp::wantsJson();

if (isset($_GET['saved'])) {
    $flashOk = t('core.common.saved');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        AiEmpOps::requireManage();
        $in = AiEmpOps::input();
        $action = (string)($in['action'] ?? '');
        if ($wantsJson && $action === 'token_issue') {
            // A runtime token is shown once, in the UI: it must not travel through assistant/agent transcripts.
            AgentHttp::error('token_issue_ui_only', 403, ['error_code' => 'token_issue_ui_only']);
            return;
        }
        $extra = AiEmpManage::handle($id, $action, $in);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'action' => $action] + $extra);
            return;
        }
        if (isset($extra['new_token'])) {
            // The plaintext token is shown exactly once: render now, no redirect.
            $newToken = $extra['new_token'];
            $emp = AiEmpEmployees::find($id) ?? $emp;
            $flashOk = t('ai_employees.flash.token_issued');
        } else {
            redirect('/ai-employees/' . $id . '?saved=1#' . $action);
            return;
        }
    } catch (AiEmpException $e) {
        if ($wantsJson) {
            AgentHttp::error($e->codeName, $e->http, ['error_code' => $e->codeName]);
            return;
        }
        $flashErr = t('ai_employees.err.generic', ['code' => $e->codeName]);
    }
}

if ($wantsJson) {
    $tasksJson = [];
    foreach (AiEmpTasks::openForEmployee($id, 100) as $t) {
        $tasksJson[] = [
            'task_id' => (int)$t['ID'],
            'title' => (string)$t['title'],
            'status' => (string)$t['EXEC_STATUS'],
            'priority' => (int)$t['PRIORITY'],
            'question' => (string)$t['WAIT_EVENT_NOTE'],
            'uncertain_external_op' => (int)$t['UNCERTAIN_EXTERNAL_OP'] === 1,
            'due_at' => (int)($t['due_at'] ?? 0),
        ];
    }
    $tasksDoneJson = [];
    $donePack = AiEmpTasks::listForManager(['employee_id' => $id, 'status' => 'done', 'limit' => 20]);
    foreach ($donePack['items'] as $t) {
        $tasksDoneJson[] = AiEmpTasks::managerListItem($t);
    }
    $journalJson = [];
    foreach (AiEmpJournal::list($id, 20) as $j) {
        $journalJson[] = [
            'id' => (int)$j['ID'],
            'type' => (string)$j['ENTRY_TYPE'],
            'title' => (string)$j['TITLE'],
            'summary' => AiEmpSupport::str((string)$j['SUMMARY_MD'], 600),
            'created_at' => (int)$j['CREATED_AT'],
        ];
    }
    $approvalsJson = [];
    foreach (AiEmpApprovals::list($id, '', 20) as $a) {
        $approvalsJson[] = [
            'approval_id' => (int)$a['ID'],
            'category' => (string)$a['CATEGORY'],
            'title' => (string)$a['TITLE'],
            'status' => (string)$a['STATUS'],
            'created_at' => (int)$a['CREATED_AT'],
        ];
    }
    $emit = [
        'ok' => true,
        'card' => AiEmpEmployees::publicCard($emp),
        'now' => AiEmpDigest::now($id),
        'managers' => class_exists(AiEmpHierarchy::class, false) ? AiEmpHierarchy::listManagers($id) : [],
        'subordinates' => class_exists(AiEmpHierarchy::class, false) ? AiEmpHierarchy::listSubordinates($id) : [],
        'recommendations' => class_exists(AiEmpRecommendations::class, false)
            ? AiEmpRecommendations::list(['manager_employee_id' => $id, 'limit' => 20])
            : ['items' => [], 'stats' => ['total' => 0, 'pending' => 0, 'matched' => 0, 'diverged' => 0]],
        'tasks' => $tasksJson,
        'tasks_done' => $tasksDoneJson,
        'approvals' => $approvalsJson,
        'journal' => $journalJson,
        'hint' => 'Full assignment + result_md: GET /ai-employees/tasks/{task_id} (ai_employees.tasks.get)',
    ];
    if (class_exists('EntityLinks', false)) {
        $emit += EntityLinks::openFields('ai_employees', 'card', $id);
    }
    AgentHttp::emit($emit);
    return;
}

$memQ = trim((string)($_GET['mq'] ?? ''));
$personaRevs = AiEmpRevisions::list($id, 'persona', 0, 20);
$instrRevs = AiEmpRevisions::list($id, 'instructions', 0, 20);
$memories = AiEmpMemory::search($id, ['q' => $memQ, 'limit' => 100, 'include_archived' => true]);
$skills = AiEmpSkills::search($id, '', 100);
$kbPersonal = AiEmpKb::listScope('personal', $id, 100);
$kbCorporate = AiEmpKb::listScope('corporate', 0, 200);
$boundIds = [];
foreach ($kbCorporate as $k) {
    $st = Database::pdo()->prepare('SELECT 1 FROM base_ai_emp_kb_bindings WHERE KB_ITEM_ID = ? AND EMPLOYEE_ID = ?');
    $st->execute([(int)$k['ID'], $id]);
    if ($st->fetchColumn()) {
        $boundIds[(int)$k['ID']] = true;
    }
}
$goals = AiEmpGoals::listAll($id);
$tasks = AiEmpTasks::openForEmployee($id, 100);
$journal = AiEmpJournal::list($id, 60);
$approvals = AiEmpApprovals::list($id, '', 100);
$tokens = AiEmpTokens::listFor($id);
$resources = AiEmpUsage::summaryForEmployee($id);

View::render('card', [
    'title' => (string)($emp['user_name'] ?? '') !== '' ? (string)$emp['user_name'] : '#' . $id,
    'emp' => $emp,
    'card' => AiEmpEmployees::publicCard($emp),
    'rules' => AiEmpPersona::rules((int)$emp['DISCLOSE_AS_DIGITAL_SPECIALIST'] === 1),
    'personaRevs' => $personaRevs,
    'instrRevs' => $instrRevs,
    'memories' => $memories,
    'memQ' => $memQ,
    'skills' => $skills,
    'kbPersonal' => $kbPersonal,
    'kbCorporate' => $kbCorporate,
    'boundIds' => $boundIds,
    'goals' => $goals,
    'tasks' => $tasks,
    'journal' => $journal,
    'approvals' => $approvals,
    'tokens' => $tokens,
    'resources' => $resources,
    'presets' => AiEmpPresets::list(),
    'newToken' => $newToken,
    'canManage' => $canManage,
    'flashOk' => $flashOk,
    'flashErr' => $flashErr,
    'endpointBase' => '/ai-employees/api',
], 'layout', 'ai_employees');
