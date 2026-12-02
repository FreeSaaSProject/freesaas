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

        ModuleManager::registerRoute('/agent/ai-employees/settings', [
            'module' => 'ai_employees',
            'public' => true,
            'csrf' => false,
            'methods' => ['GET', 'POST'],
            'handler' => static function (): void {
                require_once base_path('app/agent_http.php');
            },
        ]);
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
}
