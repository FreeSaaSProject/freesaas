<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/AiEmpSupport.php';
require_once __DIR__ . '/lib/AiEmpSecretGuard.php';
require_once __DIR__ . '/lib/AiEmpRevisions.php';
require_once __DIR__ . '/lib/AiEmpJournal.php';
require_once __DIR__ . '/lib/AiEmpEmployees.php';
require_once __DIR__ . '/lib/AiEmpTokens.php';
require_once __DIR__ . '/lib/AiEmpPersona.php';
require_once __DIR__ . '/lib/AiEmpMemory.php';
require_once __DIR__ . '/lib/AiEmpSkills.php';
require_once __DIR__ . '/lib/AiEmpKb.php';
require_once __DIR__ . '/lib/AiEmpGoals.php';
require_once __DIR__ . '/lib/AiEmpTasks.php';
require_once __DIR__ . '/lib/AiEmpApprovals.php';
require_once __DIR__ . '/lib/AiEmpContext.php';
require_once __DIR__ . '/lib/AiEmpPortability.php';
require_once __DIR__ . '/lib/AiEmpConnectionPack.php';
require_once __DIR__ . '/lib/AiEmpPresets.php';
require_once __DIR__ . '/lib/AiEmpBearer.php';
require_once __DIR__ . '/lib/AiEmpOps.php';
require_once __DIR__ . '/lib/AiEmpApi.php';
require_once __DIR__ . '/lib/AiEmpManage.php';
require_once __DIR__ . '/lib/AiEmpDigest.php';
require_once __DIR__ . '/lib/AiEmpView.php';

Assets::register('ai_employees', [
    'css' => ['ai_employees.css'],
]);

// Bearer hooks: runtime tokens (fsae_*) resolve to the employee's staff user, revocation and
// pause/disable are checked on every request, and the MCP instructions name the employee.
EventBus::on('llm.bearer.resolve', [AiEmpBearer::class, 'onResolve']);
EventBus::on('llm.bearer.validate', [AiEmpBearer::class, 'onValidate']);
EventBus::on('llm.mcp.instructions', [AiEmpBearer::class, 'onMcpInstructions']);

// Lease sweep: an expired task lease is requeued, or parked as uncertain when an external op was in flight.
Cron::register('ai_employees.sweep', [
    'module' => 'ai_employees',
    'label' => 'ai_employees.cron.sweep',
    'every' => 5,
    'handler' => static function (): array {
        $r = AiEmpTasks::sweepExpired();
        return ['ok' => true, 'processed' => $r['requeued'] + $r['uncertain'], 'requeued' => $r['requeued'], 'uncertain' => $r['uncertain']];
    },
]);

// Manager pages (session users with ai_employees.view / manage).
$pages = [
    '/ai-employees' => ['permission' => 'ai_employees.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/ai-employees/new' => ['permission' => 'ai_employees.manage', 'methods' => ['GET', 'POST'], 'file' => 'new.php'],
    '/ai-employees/{id}' => ['permission' => 'ai_employees.view', 'methods' => ['GET', 'POST'], 'file' => 'card.php'],
    '/ai-employees/{id}/export' => ['permission' => 'ai_employees.manage', 'methods' => ['GET'], 'file' => 'export.php'],
    '/ai-employees/{id}/connection-pack' => ['permission' => 'ai_employees.manage', 'methods' => ['GET'], 'file' => 'connection_pack.php'],
];
foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'ai_employees',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/ai_employees/pages/' . $file);
        },
    ]);
}

// Employee self-operations (bearer runtime tokens; reached via MCP / llm tools call).
// Routes are keyed by path: ops sharing a path (GET list + POST add) must be one route
// dispatched by HTTP method, otherwise the last registration silently replaces the first.
$aiEmpByPath = [];
foreach (AiEmpApi::routes() as $row) {
    $aiEmpByPath[(string)$row['path']][strtoupper((string)$row['method'])] = (string)$row['op'];
}
foreach ($aiEmpByPath as $path => $opsByMethod) {
    ModuleManager::registerRoute($path, [
        'module' => 'ai_employees',
        'methods' => array_keys($opsByMethod),
        'permission' => 'ai_employees.self',
        'handler' => static function () use ($opsByMethod): void {
            $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $aiEmpOp = $opsByMethod[$method] ?? (string)reset($opsByMethod);
            require base_path('modules/ai_employees/pages/api.php');
        },
    ]);
}
