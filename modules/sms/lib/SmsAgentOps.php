<?php
declare(strict_types=1);

final class SmsAgentOps
{
    private const OPS = [
        '/agent/sms/status' => [['GET'], 'sms.status', 'status', 'SMS hub health', []],
        '/agent/sms/sends' => [['GET'], 'sms.sends', 'sends', 'SMS queue', ['status', 'client_id', 'limit', 'page']],
        '/agent/sms/settings' => [['GET', 'POST'], 'sms.settings', 'settings', 'SMS hub settings', ['provider', 'sender', 'cred', 'clear', 'providers']],
    ];

    public static function register(): void
    {
        foreach (self::OPS as $path => [$methods, $opId, $handler, $descr, $params]) {
            foreach ($methods as $method) {
                $meta = ['description' => $descr];
                $meta[$method === 'GET' ? 'query' : 'body'] = $params;
                AgentOps::registerModuleOp($method, $path, $opId . ($method === 'POST' && count($methods) > 1 ? '.save' : ''), [self::class, $handler], $meta);
            }
            ModuleManager::registerRoute($path, [
                'module' => 'sms',
                'public' => true,
                'csrf' => false,
                'methods' => $methods,
                'handler' => static function (): void {
                    require_once base_path('app/agent_http.php');
                },
            ]);
        }
    }

    public static function status(): array
    {
        $provider = SmsConfig::provider();
        $balance = null;
        $client = $provider !== '' ? SmsProviders::client($provider) : null;
        if ($client !== null && method_exists($client, 'balance')) {
            try {
                $balance = $client->balance();
            } catch (Throwable $e) {
                $balance = ['ok' => false, 'error' => $e->getMessage()];
            }
        }
        return [
            'ok' => true,
            'tables_ready' => SmsSendsRepository::tableReady(),
            'provider' => $provider,
            'providers' => array_keys(SmsProviders::all()),
            'balance' => $balance,
            'http' => 200,
        ];
    }

    public static function sends(): array
    {
        $in = AgentOps::requestInput();
        $limit = min(200, max(1, (int)($in['limit'] ?? 50)));
        $page = max(1, (int)($in['page'] ?? 1));
        $r = SmsSendsRepository::list([
            'status' => (int)($in['status'] ?? 0),
            'client_id' => (int)($in['client_id'] ?? 0),
            'limit' => $limit,
            'offset' => ($page - 1) * $limit,
        ]);
        return ['ok' => true, 'total' => $r['total'], 'items' => $r['items'], 'http' => 200];
    }

    public static function settings(): array
    {
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            SmsConfig::saveFromPost(AgentOps::requestInput());
        }
        return ['ok' => true, 'settings' => SmsConfig::formValues(), 'http' => 200];
    }
}
