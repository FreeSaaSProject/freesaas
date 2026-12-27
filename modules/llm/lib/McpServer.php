<?php
declare(strict_types=1);

/**
 * MCP Streamable HTTP transport for outside assistants.
 *
 * @see https://modelcontextprotocol.io/specification/2025-03-26/basic/transports
 * @see https://developers.openai.com/api/docs/guides/custom-mcp-server
 */
final class McpServer
{
    public const PROTOCOL = '2025-03-26';

    /** Upper bound for one tools/call text result (compacted to valid JSON above this). */
    private const TOOL_RESULT_MAX_BYTES = 100000;

    public static function handle(): void
    {
        OAuthServer::corsHeaders();
        header('Access-Control-Expose-Headers: Mcp-Session-Id, WWW-Authenticate');

        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        if (!self::originAllowed()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo '{"error":"origin_not_allowed"}';
            exit;
        }

        if (!ModuleManager::isEnabled('assistant') || !class_exists('AssistantTools', false)) {
            self::jsonRpcError(null, -32000, 'assistant module required for MCP tools', 503);
        }

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if ($method === 'DELETE') {
            // Stateless sessions — acknowledge client teardown.
            http_response_code(200);
            exit;
        }

        if ($method === 'GET') {
            self::handleGet();
            return;
        }

        if ($method !== 'POST') {
            http_response_code(405);
            header('Allow: GET, POST, DELETE, OPTIONS');
            exit;
        }

        self::handlePost();
    }

    private static function handleGet(): void
    {
        $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
        // Streamable HTTP: GET opens an optional SSE listen stream; we never push server-initiated
        // messages, so the spec asks for 405. An SSE answer that closes at once makes clients
        // (Hermes, Claude…) reopen it every second for as long as they run — a constant poll.
        if (stripos($accept, 'text/event-stream') !== false) {
            header('Allow: POST, DELETE, OPTIONS');
            http_response_code(405);
            exit;
        }
        // Non-SSE GET: discovery JSON (no auth).
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'ok' => true,
            'mcp' => true,
            'transport' => 'streamable-http',
            'protocol' => self::PROTOCOL,
            'server' => 'freesaas-llm',
            'authorization_servers' => [OAuthServer::publicBaseUrl()],
            'resource' => OAuthServer::mcpUrl(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    private static function handlePost(): void
    {
        $raw = file_get_contents('php://input');
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($body)) {
            self::jsonRpcError(null, -32700, 'Parse error', 400);
        }

        // Batch: process first JSON-RPC request; notifications-only → 202
        if (self::isListArray($body) && $body !== []) {
            $hasRequest = false;
            foreach ($body as $item) {
                if (is_array($item) && isset($item['method']) && array_key_exists('id', $item)) {
                    $hasRequest = true;
                    $body = $item;
                    break;
                }
            }
            if (!$hasRequest) {
                http_response_code(202);
                exit;
            }
        }

        $id = $body['id'] ?? null;
        $rpcMethod = (string)($body['method'] ?? '');
        $params = is_array($body['params'] ?? null) ? $body['params'] : [];
        $isNotification = !array_key_exists('id', $body);

        // Notification / response-only → 202
        if ($isNotification || $rpcMethod === '') {
            if ($rpcMethod === 'notifications/initialized' || $rpcMethod === 'initialized') {
                http_response_code(202);
                exit;
            }
            if ($rpcMethod !== '') {
                http_response_code(202);
                exit;
            }
            self::jsonRpcError(null, -32600, 'Invalid Request', 400);
        }

        // Mixed auth: initialize / tools/list / ping without bearer.
        // tools/call requires OAuth.
        if ($rpcMethod === 'initialize') {
            $sessionId = bin2hex(random_bytes(16));
            header('Mcp-Session-Id: ' . $sessionId);
            $mod = ModuleManager::get('llm') ?? [];
            self::jsonRpcResult($id, [
                'protocolVersion' => self::PROTOCOL,
                'capabilities' => [
                    'tools' => new stdClass(),
                    'experimental' => ['freesaas' => ['info' => true, 'hints' => true, 'preview' => true, 'key' => McpPeer::KEY]],
                ],
                'serverInfo' => [
                    'name' => 'freesaas-llm',
                    'title' => 'FreeSaaS',
                    'version' => (string)($mod['version'] ?? '0.2.0'),
                ],
                'instructions' => self::instructions(),
            ]);
        }

        if ($rpcMethod === 'ping') {
            self::jsonRpcResult($id, new stdClass());
        }

        if ($rpcMethod === 'tools/list') {
            $ctx = BearerAuth::resolve();
            $tools = self::buildToolsList($ctx);
            self::jsonRpcResult($id, ['tools' => $tools]);
        }

        if (strncmp($rpcMethod, 'freesaas/', 9) === 0) {
            $ctx = BearerAuth::resolve();
            if ($ctx === null) {
                self::unauthorized($id);
            }
            $result = BearerAuth::runAsContext($ctx, static fn(): ?array => McpPeer::call($rpcMethod, $params));
            if ($result !== null) {
                self::jsonRpcResult($id, $result);
            }
        }

        if ($rpcMethod === 'tools/call') {
            $ctx = BearerAuth::resolve();
            if ($ctx === null) {
                self::unauthorized($id);
            }
            BearerAuth::runAsContext($ctx, static function () use ($id, $params, $ctx) {
                self::handleToolsCall($id, $params, $ctx);
            });
        }

        self::jsonRpcError($id, -32601, 'Method not found: ' . $rpcMethod, 200);
    }

    /**
     * @param array{user_id:int,client_id:string,scope:string}|null $ctx
     * @return list<array<string,mixed>>
     */
    private static function buildToolsList(?array $ctx): array
    {
        $scope = is_array($ctx) ? (string)$ctx['scope'] : OAuthServer::SCOPE_READ;
        $ops = [];
        if ($ctx !== null) {
            $ops = BearerAuth::runAsContext($ctx, static function () {
                return AssistantTools::availableOps();
            });
        } else {
            // Anonymous discovery catalog (mixed auth) — no permission filter yet.
            $ops = self::discoveryOps();
        }
        $profile = self::requestProfile();
        if ($profile !== '') {
            $ops = AssistantTools::filterByProfile($ops, $profile);
        }

        $tools = [];
        foreach ($ops as $op) {
            if (($op['side_effect'] ?? 'read') === 'write' && !OAuthServer::hasScope($scope, OAuthServer::SCOPE_WRITE)) {
                // Still list write tools anonymously so the client can show them; call will require ops.write.
                if ($ctx !== null) {
                    continue;
                }
            }
            $schema = $op['parameters'] ?? [
                'type' => 'object',
                'properties' => new stdClass(),
                'additionalProperties' => true,
            ];
            if (isset($schema['properties']) && is_array($schema['properties']) && $schema['properties'] === []) {
                $schema['properties'] = new stdClass();
            }
            $isRead = ($op['side_effect'] ?? 'read') === 'read';
            $tools[] = [
                'name' => $op['function_name'],
                'description' => $op['description'],
                'inputSchema' => $schema,
                'annotations' => [
                    'readOnlyHint' => $isRead,
                    'destructiveHint' => !$isRead,
                    'openWorldHint' => true,
                    'title' => $op['id'],
                ],
            ];
        }
        return $tools;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function discoveryOps(): array
    {
        $out = [];
        foreach (AgentHttp::allOps() as $op) {
            if (empty($op['assistant'])) {
                continue;
            }
            if (!isset(ModuleManager::routes()[(string)$op['path']])) {
                continue;
            }
            $side = (string)($op['side_effect'] ?? 'read');
            $params = is_array($op['parameters'] ?? null) ? $op['parameters'] : [
                'type' => 'object',
                'properties' => new stdClass(),
                'additionalProperties' => true,
            ];
            $desc = (string)($op['description'] ?? $op['id']);
            if ($side === 'write') {
                $desc .= ' [requires ops.write OAuth scope]';
            }
            $out[] = [
                'id' => (string)$op['id'],
                'description' => $desc,
                'side_effect' => $side,
                'parameters' => $params,
                'function_name' => AssistantTools::opIdToFunctionName((string)$op['id']),
            ];
        }
        usort($out, static function (array $a, array $b): int {
            return strcmp($a['id'], $b['id']);
        });
        $profile = self::requestProfile();
        if ($profile !== '') {
            $out = AssistantTools::filterByProfile($out, $profile);
        }
        return $out;
    }

    /**
     * @param mixed $id
     * @param array<string,mixed> $params
     * @param array{user_id:int,client_id:string,scope:string} $ctx
     */
    private static function handleToolsCall($id, array $params, array $ctx): void
    {
        $scope = (string)$ctx['scope'];
        $name = (string)($params['name'] ?? '');
        $args = $params['arguments'] ?? [];
        if (!is_array($args)) {
            $args = [];
        }
        if ($name === '') {
            self::jsonRpcError($id, -32602, 'name required', 200);
        }

        $profile = self::requestProfile();
        $opsCatalog = AssistantTools::availableOps();
        if ($profile !== '') {
            $opsCatalog = AssistantTools::filterByProfile($opsCatalog, $profile);
        }

        $op = null;
        $byFn = [];
        foreach ($opsCatalog as $row) {
            $byFn[(string)$row['function_name']] = $row;
        }
        if (isset($byFn[$name])) {
            $op = $byFn[$name];
        } else {
            $opId = strpos($name, '.') !== false ? $name : AssistantTools::functionNameToOpId($name);
            foreach ($opsCatalog as $row) {
                if ($row['id'] === $opId || $row['function_name'] === $name) {
                    $op = $row;
                    break;
                }
            }
        }

        if ($op === null) {
            self::jsonRpcResult($id, [
                'content' => [['type' => 'text', 'text' => self::unavailableToolReason($name)]],
                'isError' => true,
            ]);
        }
        if ($op['side_effect'] === 'write' && !OAuthServer::hasScope($scope, OAuthServer::SCOPE_WRITE)) {
            self::jsonRpcResult($id, [
                'content' => [['type' => 'text', 'text' => 'insufficient_scope: ops.write required']],
                'isError' => true,
            ]);
        }

        $call = static fn(): array => AssistantTools::invoke((string)$op['id'], $args);
        $key = $params['_meta'][McpPeer::KEY] ?? '';
        $inv = $op['side_effect'] === 'write' && is_string($key) ? McpPeer::once($ctx, $key, (string)$op['id'], $args, $call) : $call();
        // Prefer full page JSON (detail/stages/…) on failure; do not strip to error alone.
        if ($inv['ok']) {
            $payload = is_array($inv['data'] ?? null) ? $inv['data'] : ['ok' => true];
        } elseif (is_array($inv['data'] ?? null)) {
            $payload = $inv['data'];
            if (!array_key_exists('ok', $payload)) {
                $payload['ok'] = false;
            }
            if (!isset($payload['error']) || (string)$payload['error'] === '') {
                $payload['error'] = (string)($inv['error'] ?? 'error');
            }
        } else {
            $payload = ['ok' => false, 'error' => (string)($inv['error'] ?? 'error')];
        }
        // Valid JSON even when large: never byte-chop (breaks JSON and UTF-8 for the client).
        $text = AssistantToolPayload::encodeToolContent($payload, self::TOOL_RESULT_MAX_BYTES);
        self::jsonRpcResult($id, [
            'content' => [['type' => 'text', 'text' => $text]],
            'isError' => !$inv['ok'],
        ]);
    }

    /** Explain why a tools/call name is not callable (helps the client pick another tool). */
    private static function unavailableToolReason(string $name): string
    {
        $opId = strpos($name, '.') !== false ? $name : AssistantTools::functionNameToOpId($name);
        $meta = null;
        foreach (AgentHttp::allOps() as $row) {
            if ((string)($row['id'] ?? '') === $opId) {
                $meta = $row;
                break;
            }
        }
        if ($meta === null) {
            return 'Unknown tool: ' . $name . ' (no such agent op; call tools/list for the current catalog)';
        }
        if (empty($meta['assistant'])) {
            return 'Tool not exposed over MCP: ' . $name . ' (agent op ' . $opId . ' is assistant:false)';
        }
        if (!isset(ModuleManager::routes()[(string)($meta['path'] ?? '')])) {
            return 'Tool unavailable: ' . $name . ' (route not registered; module disabled?)';
        }
        $perm = trim((string)($meta['permission'] ?? ''));
        $cap = trim((string)($meta['capability'] ?? ''));
        $need = $cap !== '' ? 'capability ' . $cap : ($perm !== '' ? 'permission ' . $perm : 'access');
        return 'Forbidden tool: ' . $name . ' (current user lacks ' . $need . ')';
    }

    private static function instructions(): string
    {
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day') ?: time());
        $name = class_exists('AssistantConfig', false)
            ? AssistantConfig::displayName()
            : 'FreeSaaS';
        $base = t('assistant.system_prompt', [
            'name' => $name,
            'company_part' => '',
        ]);
        if ($base === '' || $base === 'assistant.system_prompt') {
            $base = 'FreeSaaS spa ops tools. Use tools for facts; never invent KPIs.';
        }
        $extra = " Today is {$today}. Yesterday is {$yesterday}."
            . ' Prefer tools over guesses. Write tools need ops.write scope;'
            . ' Your client asks the user to confirm write actions.';
        if (self::requestProfile() === 'finance') {
            $extra .= ' Profile=finance: use only finance/BI/ops tools from the narrowed catalog.';
        }
        $text = $base . $extra;
        // Modules may append token-specific guidance (ai_employees: "call context.get first").
        $hook = EventBus::emit('llm.mcp.instructions', [
            'text' => $text,
            'ctx' => BearerAuth::resolve(),
        ]);
        if (is_array($hook) && isset($hook['text']) && is_string($hook['text'])) {
            $text = $hook['text'];
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($text, 'UTF-8') > 512) {
                $text = mb_substr($text, 0, 509, 'UTF-8') . '…';
            }
        } elseif (strlen($text) > 512) {
            $text = substr($text, 0, 509) . '…';
            // Avoid splitting a UTF-8 sequence at the cut.
            $text = preg_replace('/[\x80-\xBF]?$/', '', $text) . '…';
        }
        return $text;
    }

    /** @param array<mixed> $arr */
    private static function isListArray(array $arr): bool
    {
        if ($arr === []) {
            return true;
        }
        return array_keys($arr) === range(0, count($arr) - 1);
    }

    private static function originAllowed(): bool
    {
        $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') {
            return true; // non-browser clients
        }
        $host = parse_url($origin, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        $host = strtolower($host);
        if (OAuthServer::isLoopbackHost($host) || OAuthServer::isTrustedOAuthHost($host)) {
            return true;
        }
        if (in_array($host, OAuthServer::trustedRedirectOnlyHosts(), true)) {
            return true;
        }
        $public = OAuthServer::publicBaseUrl();
        $pubHost = parse_url($public, PHP_URL_HOST);
        if (is_string($pubHost) && strtolower($pubHost) === $host) {
            return true;
        }
        // Same host as this request
        $reqHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        if ($reqHost !== '' && ($host === $reqHost || $host === explode(':', $reqHost)[0])) {
            return true;
        }
        return false;
    }

    /**
     * Optional tool profile: ?profile=finance or header X-FreeSaaS-Profile: finance.
     * Narrows tools/list (and call catalog) to finance-related modules.
     */
    private static function requestProfile(): string
    {
        $raw = trim((string)($_GET['profile'] ?? ''));
        if ($raw === '') {
            $raw = trim((string)($_SERVER['HTTP_X_FREESAAS_PROFILE'] ?? ''));
        }
        $raw = strtolower($raw);
        return in_array($raw, ['finance', 'all', 'full'], true) ? $raw : '';
    }

    /** @param mixed $id */
    private static function unauthorized($id): void
    {
        $meta = OAuthServer::publicBaseUrl() . '/.well-known/oauth-protected-resource';
        header('WWW-Authenticate: Bearer realm="freesaas", resource_metadata="' . $meta . '"');
        $msg = BearerAuth::hasBearerHeader()
            ? 'invalid_token: Bearer rejected (expired, revoked, or unknown)'
            : 'Authentication required: no Bearer token on request (token exchange may have failed, or reverse-proxy dropped Authorization)';
        self::jsonRpcError($id, -32001, $msg, 401);
    }

    /** @param mixed $id @param mixed $result */
    private static function jsonRpcResult($id, $result): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }
        $payload = json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ], $flags);
        if ($payload === false) {
            $payload = '{"jsonrpc":"2.0","id":' . json_encode($id) . ',"result":{}}';
        }
        echo $payload;
        exit;
    }

    /** @param mixed $id */
    private static function jsonRpcError($id, int $code, string $message, int $http = 200): void
    {
        http_response_code($http);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
