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

$wantsJson = AgentHttp::wantsJson();
$in = AiEmpSupport::requestParams();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($in['action'] ?? $_POST['action'] ?? '');
    if ($action === '' && $wantsJson) {
        $action = $sessionId > 0
            ? ((isset($in['score']) || isset($in['notes'])) ? 'finish' : 'send')
            : 'create';
    }
    try {
        if ($action === 'create') {
            $created = AiEmpQa::create($id, $actor, (string)($in['title'] ?? ''), $in);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true] + $created + AiEmpQa::get((int)$created['session_id']));
            }
            redirect('/ai-employees/' . $id . '/qa/' . (int)$created['session_id']);
        }
        if ($action === 'send' && $sessionId > 0) {
            $sent = AiEmpQa::send($sessionId, (string)($in['text'] ?? ''), $actor);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true] + $sent + AiEmpQa::get($sessionId));
            }
            redirect('/ai-employees/' . $id . '/qa/' . $sessionId);
        }
        if ($action === 'finish' && $sessionId > 0) {
            AiEmpQa::finish($sessionId, (int)($in['score'] ?? 0), (string)($in['notes'] ?? ''));
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true] + AiEmpQa::get($sessionId));
            }
            redirect('/ai-employees/' . $id . '/qa/' . $sessionId);
        }
        if ($action === 'fire_deferred' && $sessionId > 0) {
            $fired = AiEmpQa::fireDeferred($sessionId, $actor);
            if ($wantsJson) {
                AgentHttp::emit($fired + AiEmpQa::get($sessionId));
            }
            flash_set('ok', t('ai_employees.qa.fire_deferred_done', ['n' => (int)$fired['fired']]));
            redirect('/ai-employees/' . $id . '/qa/' . $sessionId);
        }
    } catch (AiEmpException $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), $e->http, ['error_code' => $e->codeName]);
        }
        $msg = match ($e->codeName) {
            'qa_no_deferred' => t('ai_employees.qa.fire_deferred_empty'),
            'budget_exhausted' => t('ai_employees.qa.budget_exhausted'),
            default => $e->getMessage(),
        };
        flash_set('error', $msg);
        redirect('/ai-employees/' . $id . '/qa' . ($sessionId > 0 ? '/' . $sessionId : ''));
    }
}

$sessions = AiEmpQa::listForEmployee($id);
$detail = $sessionId > 0 ? AiEmpQa::get($sessionId) : null;

if ($wantsJson) {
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
