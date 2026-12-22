<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$emp = AiEmpEmployees::find($id);
if ($emp === null) {
    AgentHttp::error('not_found', 404, ['error_code' => 'not_found']);
    return;
}

$bundle = AiEmpPortability::bundle($emp);
EventBus::emit('security.event', ['type' => 'export.ai_employee', 'severity' => 'info', 'data' => ['kind' => 'bundle', 'employee' => (string)$emp['UID']]]);
$json = AiEmpSupport::json($bundle);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'bundle' => $bundle]);
    return;
}

header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="ai-employee-' . (string)$emp['UID'] . '.json"');
echo $json;
