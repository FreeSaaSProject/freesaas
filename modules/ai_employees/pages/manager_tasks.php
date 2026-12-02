<?php
declare(strict_types=1);

/**
 * Manager task read API: list (incl. done) + get one with assignment body and result_md.
 * Paths: GET /ai-employees/tasks , GET /ai-employees/tasks/{id}
 */
$wantsJson = AgentHttp::wantsJson();
if (!$wantsJson) {
    // HTML chrome still lands on the employee list; this surface is agent/JSON first.
    redirect('/ai-employees');
    return;
}

$taskId = (int)(Router::param('id') ?? 0);
if ($taskId > 0) {
    $row = AiEmpTasks::findAny($taskId);
    if ($row === null) {
        AgentHttp::error('task_not_found', 404, ['error_code' => 'task_not_found']);
        return;
    }
    $task = AiEmpTasks::managerView($row);
    $emit = ['ok' => true, 'task' => $task];
    if (class_exists('EntityLinks', false) && (int)$task['employee_id'] > 0) {
        $emit += EntityLinks::openFields('ai_employees', 'card', (int)$task['employee_id']);
    }
    AgentHttp::emit($emit);
    return;
}

$employeeId = (int)($_GET['employee_id'] ?? $_GET['id'] ?? 0);
$status = trim((string)($_GET['status'] ?? ''));
$limit = (int)($_GET['limit'] ?? 20);
$offset = (int)($_GET['offset'] ?? 0);
$pack = AiEmpTasks::listForManager([
    'employee_id' => $employeeId,
    'status' => $status,
    'limit' => $limit,
    'offset' => $offset,
]);
$items = [];
foreach ($pack['items'] as $row) {
    $items[] = AiEmpTasks::managerListItem($row);
}
AgentHttp::emit([
    'ok' => true,
    'total' => (int)$pack['total'],
    'items' => $items,
    'filters' => [
        'employee_id' => $employeeId,
        'status' => $status,
        'limit' => max(1, min(100, $limit > 0 ? $limit : 20)),
        'offset' => max(0, $offset),
    ],
]);
