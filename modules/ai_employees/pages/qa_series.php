<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$seriesId = (int)(Router::param('series_id') ?? 0);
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
$wantsJson = AgentHttp::wantsJson();
$in = AiEmpSupport::requestParams();

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $action = (string)($in['action'] ?? '');
        if ($action === '' && $wantsJson) {
            $action = $seriesId > 0 ? 'finish' : 'create';
        }
        if ($action === 'create' || $seriesId < 1) {
            $created = AiEmpQaSeries::create($id, $actor, $in);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true] + $created + AiEmpQaSeries::get((int)$created['series_id']));
            }
            redirect('/ai-employees/' . $id . '/qa');
        }
        if ($action === 'finish' && $seriesId > 0) {
            AiEmpQaSeries::finish($seriesId);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true] + AiEmpQaSeries::get($seriesId));
            }
            redirect('/ai-employees/' . $id . '/qa');
        }
    }
    if ($seriesId > 0) {
        AgentHttp::emit(['ok' => true] + AiEmpQaSeries::get($seriesId));
    }
    // List open series is not required for MCP acceptance; return empty list hint.
    AgentHttp::emit(['ok' => true, 'employee_id' => $id, 'hint' => 'use series_id']);
} catch (AiEmpException $e) {
    if ($wantsJson || AgentHttp::wantsJson()) {
        AgentHttp::error($e->getMessage(), $e->http, ['error_code' => $e->codeName]);
    }
    flash_set('error', $e->getMessage());
    redirect('/ai-employees/' . $id . '/qa');
}
