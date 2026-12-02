<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$emp = AiEmpEmployees::find($id);
if ($emp === null) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error('not_found', 404, ['error_code' => 'not_found']);
    }
    http_response_code(404);
    echo 'not_found';
    exit;
}
AiEmpOps::requireManage();
$actor = AiEmpOps::actorUserId();
$in = AiEmpSupport::requestParams();
$path = (string)($_SERVER['REQUEST_URI'] ?? '');
$isCatalog = str_contains($path, '/models/catalog');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        if ($isCatalog) {
            AgentHttp::emit(['ok' => true] + AiEmpModels::listCatalog());
            return;
        }
        AgentHttp::emit(['ok' => true] + AiEmpModels::get($id));
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $out = AiEmpModels::set($id, $in, $actor);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($out);
            return;
        }
        flash_set('ok', t('ai_employees.models.saved'));
        redirect('/ai-employees/' . $id);
    }
} catch (AiEmpException $e) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error($e->getMessage(), $e->http, ['error_code' => $e->codeName]);
    }
    flash_set('error', $e->getMessage());
    redirect('/ai-employees/' . $id);
}

http_response_code(405);
echo 'method_not_allowed';
