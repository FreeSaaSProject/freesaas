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

if (isset($_GET['saved'])) {
    $flashOk = t('core.common.saved');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        AiEmpOps::requireManage();
        $in = AiEmpOps::input();
        $action = (string)($in['action'] ?? '');
        $extra = AiEmpManage::handle($id, $action, $in);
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
        $flashErr = t('ai_employees.err.generic', ['code' => $e->codeName]);
    }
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
    'presets' => AiEmpPresets::list(),
    'newToken' => $newToken,
    'canManage' => $canManage,
    'flashOk' => $flashOk,
    'flashErr' => $flashErr,
    'endpointBase' => '/ai-employees/api',
], 'layout', 'ai_employees');
