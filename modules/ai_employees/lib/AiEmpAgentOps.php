<?php
declare(strict_types=1);

/** Surface A (`/agent/ai-employees/*`) — agent_token; OpenRouter key masked in responses. */
final class AiEmpAgentOps
{
    public static function register(): void
    {
        AgentOps::registerModuleOp('GET', '/agent/ai-employees/settings', 'ai_employees.settings.get', [self::class, 'settingsGet'], [
            'description' => 'ai_employees.ini settings (openrouter_api_key masked) + QA budget ceilings',
        ]);
        AgentOps::registerModuleOp('POST', '/agent/ai-employees/settings', 'ai_employees.settings.save', [self::class, 'settingsSave'], [
            'description' => 'Save ai_employees.ini; only keys present in the body change; masked openrouter_api_key keeps the key',
            'body' => [
                'openrouter_api_key',
                'qa_series_budget_max_usd',
                'qa_series_budget_default_usd',
                'qa_per_call_reserve_usd',
            ],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/ai-employees/hierarchy', 'ai_employees.hierarchy.get', [self::class, 'hierarchyGet'], [
            'description' => 'List managers, subordinates, and Dry Run recommendations for an employee',
            'query' => ['employee_id', 'manager_employee_id', 'status', 'limit'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/ai-employees/hierarchy', 'ai_employees.hierarchy.post', [self::class, 'hierarchyPost'], [
            'description' => 'Manage hierarchy (action=manager_add|manager_remove|task_cancel|recommend)',
            'body' => ['action', 'employee_id', 'manager_employee_id', 'manager_user_id', 'triggers', 'cooldown_sec', 'dry_run', 'link_id', 'task_id', 'reason'],
        ]);

        foreach (['/agent/ai-employees/settings', '/agent/ai-employees/hierarchy'] as $path) {
            ModuleManager::registerRoute($path, [
                'module' => 'ai_employees',
                'public' => true,
                'csrf' => false,
                'methods' => ['GET', 'POST'],
                'handler' => static function (): void {
                    require_once base_path('app/agent_http.php');
                },
            ]);
        }
    }

    /** @return array<string,mixed> */
    public static function settingsGet(): array
    {
        return [
            'ok' => true,
            'settings' => AiEmpConfig::publicSettings(),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function settingsSave(): array
    {
        $in = AgentOps::requestInput();
        try {
            AiEmpConfig::saveFromInput($in);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }

        return array_merge(self::settingsGet(), ['message' => 'saved']);
    }

    /** @return array<string,mixed> */
    public static function hierarchyGet(): array
    {
        $in = AgentOps::requestInput();
        $empId = max(0, (int)($in['employee_id'] ?? 0));
        $mgrEmpId = max(0, (int)($in['manager_employee_id'] ?? 0));
        return [
            'ok' => true,
            'managers' => $empId > 0 ? AiEmpHierarchy::listManagers($empId) : [],
            'subordinates' => $mgrEmpId > 0 ? AiEmpHierarchy::listSubordinates($mgrEmpId) : [],
            'recommendations' => AiEmpRecommendations::list([
                'manager_employee_id' => $mgrEmpId,
                'target_employee_id' => $empId,
                'status' => (string)($in['status'] ?? ''),
                'limit' => (int)($in['limit'] ?? 50),
            ]),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function hierarchyPost(): array
    {
        $in = AgentOps::requestInput();
        $action = trim((string)($in['action'] ?? ''));
        $empId = max(0, (int)($in['employee_id'] ?? 0));
        try {
            if ($action === 'manager_add') {
                return ['ok' => true, 'manager' => AiEmpHierarchy::addManager($empId, $in, 0), 'http' => 200];
            }
            if ($action === 'manager_remove') {
                return ['ok' => true, 'removed' => AiEmpHierarchy::removeManager($empId, (int)($in['link_id'] ?? 0), 0), 'http' => 200];
            }
            if ($action === 'task_cancel') {
                AiEmpTasks::cancel($empId, (int)($in['task_id'] ?? 0), (string)($in['reason'] ?? 'cancelled via agent_token'), 0);
                return ['ok' => true, 'cancelled' => true, 'task_id' => (int)($in['task_id'] ?? 0), 'http' => 200];
            }
            if ($action === 'recommend') {
                $recId = AiEmpRecommendations::record((int)($in['manager_employee_id'] ?? 0), $empId, $in);
                return ['ok' => true, 'recommendation_id' => $recId, 'http' => 200];
            }
            return ['ok' => false, 'error' => 'unknown_action', 'http' => 400];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => $e instanceof AiEmpException ? $e->http : 400];
        }
    }
}
