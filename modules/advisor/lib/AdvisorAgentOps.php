<?php
declare(strict_types=1);

/**
 * Surface A (/agent/advisor, agent_token): same items as /advisor but without per-user filtering.
 */
final class AdvisorAgentOps
{
    public static function register(): void
    {
        AgentOps::registerModuleOp('GET', '/agent/advisor', 'advisor.token.list', [self::class, 'list'], [
            'description' => 'Recommendations and health items (id, owner, severity, title, detail, why, risk, href, action), hidden flag per item, counts, last recalc time',
        ]);
        ModuleManager::registerRoute('/agent/advisor', [
            'module' => 'advisor',
            'public' => true,
            'csrf' => false,
            'methods' => ['GET'],
            'handler' => static function (): void {
                require_once base_path('app/agent_http.php');
            },
        ]);
    }

    /** @return array<string,mixed> */
    public static function list(): array
    {
        $data = AdvisorCollector::build(['caps' => false, 'snooze' => false, 'user_id' => 0]);
        $items = $data['items'];
        foreach ($data['hidden'] as $it) {
            $it['hidden'] = true;
            $items[] = $it;
        }
        return [
            'ok' => true,
            'status' => $data['status'],
            'counts' => $data['counts'],
            'items' => $items,
            'last_recalc' => $data['recalc_ts'],
            'http' => 200,
        ];
    }
}
