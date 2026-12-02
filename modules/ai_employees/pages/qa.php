<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$sessionId = (int)(Router::param('session_id') ?? 0);
$emp = AiEmpEmployees::find($id);
if ($emp === null) {
    http_response_code(404);
    echo 'not_found';
    exit;
}
AiEmpOps::requireManage();
$actor = AiEmpOps::actorUserId();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'create') {
            $created = AiEmpQa::create($id, $actor, (string)($_POST['title'] ?? ''));
            redirect('/ai-employees/' . $id . '/qa/' . (int)$created['session_id']);
        }
        if ($action === 'send' && $sessionId > 0) {
            AiEmpQa::send($sessionId, (string)($_POST['text'] ?? ''), $actor);
            redirect('/ai-employees/' . $id . '/qa/' . $sessionId);
        }
        if ($action === 'finish' && $sessionId > 0) {
            AiEmpQa::finish($sessionId, (int)($_POST['score'] ?? 0), (string)($_POST['notes'] ?? ''));
            redirect('/ai-employees/' . $id . '/qa/' . $sessionId);
        }
    } catch (AiEmpException $e) {
        flash_set('error', $e->getMessage());
        redirect('/ai-employees/' . $id . '/qa' . ($sessionId > 0 ? '/' . $sessionId : ''));
    }
}

$sessions = AiEmpQa::listForEmployee($id);
$detail = $sessionId > 0 ? AiEmpQa::get($sessionId) : null;

if (AgentHttp::wantsJson()) {
    if ($sessionId > 0) {
        AgentHttp::emit(['ok' => true] + ($detail ?? []));
    } else {
        AgentHttp::emit(['ok' => true, 'sessions' => $sessions]);
    }
    exit;
}

$title = t('ai_employees.qa.title');
View::render('qa', [
    'title' => $title,
    'emp' => $emp,
    'id' => $id,
    'sessions' => $sessions,
    'detail' => $detail,
    'session_id' => $sessionId,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('ai_employees.menu.list'), 'href' => '/ai-employees'],
        ['label' => (string)($emp['user_name'] ?? $emp['UID']), 'href' => '/ai-employees/' . $id],
        ['label' => $title, 'current' => true],
    ]),
], 'layout', 'ai_employees');
