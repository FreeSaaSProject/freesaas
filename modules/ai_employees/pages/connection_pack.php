<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$emp = AiEmpEmployees::find($id);
if ($emp === null) {
    AgentHttp::error('not_found', 404, ['error_code' => 'not_found']);
    return;
}

$pack = AiEmpConnectionPack::build($emp);
EventBus::emit('security.event', ['type' => 'export.ai_employee', 'severity' => 'warn', 'data' => ['kind' => 'connection_pack', 'employee' => (string)$emp['UID']]]);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'pack' => $pack]);
    return;
}

header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="ai-employee-pack-' . (string)$emp['UID'] . '.json"');
echo AiEmpSupport::json($pack);
