<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$emp = AiEmpEmployees::find($id);
if ($emp === null) {
    http_response_code(404);
    echo 'not_found';
    exit;
}
AiEmpOps::requireManage();
$q = trim((string)($_GET['q'] ?? ''));
$hostId = (int)($_GET['host_id'] ?? 0);
$result = $q !== ''
    ? AiEmpKnowledge::search($id, ['q' => $q, 'limit' => (int)($_GET['limit'] ?? 12), 'host_id' => $hostId])
    : ['ok' => true, 'q' => '', 'hits' => [], 'sources' => [], 'hint' => ''];
$pack = null;
try {
    $pack = AiEmpKnowledgePack::meta($id, $hostId);
} catch (Throwable $e) {
    $pack = ['error' => $e->getMessage()];
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'employee_id' => $id,
        'knowledge' => $result,
        'knowledge_pack' => $pack,
    ]);
    exit;
}

$title = t('ai_employees.knowledge.probe_title');
View::render('knowledge_search', [
    'title' => $title,
    'emp' => $emp,
    'id' => $id,
    'q' => $q,
    'result' => $result,
    'pack' => $pack,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('ai_employees.menu.list'), 'href' => '/ai-employees'],
        ['label' => (string)($emp['user_name'] ?? $emp['UID']), 'href' => '/ai-employees/' . $id],
        ['label' => $title, 'current' => true],
    ]),
], 'layout', 'ai_employees');
