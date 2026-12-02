<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$emp = AiEmpEmployees::find($id);
if ($emp === null) {
    if (class_exists('AgentHttp', false) && AgentHttp::wantsJson()) {
        AgentHttp::error('not_found', 404);
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('ai_employees.err.generic', ['code' => 'not_found']),
    ]);
    return;
}

$summary = AiEmpUsage::summaryForEmployee($id);
if (class_exists('AgentHttp', false) && AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'employee_id' => $id,
        'windows' => $summary['windows'],
        'recent' => $summary['recent'],
        'by_task' => $summary['by_task'],
    ]);
    return;
}

redirect('/ai-employees/' . $id . '#resources');
