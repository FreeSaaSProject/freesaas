<?php
declare(strict_types=1);

/**
 * Assistant tools = enabled modules' agent.ops (auto catalog + in-process dispatch).
 * No per-module AssistantTools::register — pages already speak AgentHttp JSON.
 */
final class AssistantTools
{
    /**
     * Tools available to the current Auth user (permission + assistant:true ops).
     *
     * @return list<array{
     *   id:string,method:string,path:string,permission:string,description:string,
     *   side_effect:string,parameters:array,function_name:string,module:string
     * }>
     */
    /** Module ids for profile=finance (MCP / assistant fin-director preset). */
    public const PROFILE_FINANCE_MODULES = [
        'ledger', 'finance', 'banks', 'funds', 'budget', 'payments', 'recons', 'remittances',
        'liquid_assets', 'acquiring', 'bi', 'rates', 'procents', 'stocks', 'suppliers',
        'certificates', 'orders', 'procedures', 'workweeks', 'branches', 'clients',
        'acquisition', 'norms', 'catalog', 'core',
    ];

    /** More descriptions than this at once would crowd out the talk. */
    private const MAX_UNLOCK = 120;

    public static function availableOps(): array
    {
        $out = [];
        foreach (AgentHttp::allOps() as $op) {
            if (empty($op['assistant'])) {
                continue;
            }
            $perm = (string)($op['permission'] ?? '');
            if ($perm !== '' && !Auth::can($perm)) {
                continue;
            }
            $cap = trim((string)($op['capability'] ?? ''));
            if ($cap !== '' && !Auth::capability($cap)) {
                continue;
            }
            if (!isset(ModuleManager::routes()[(string)$op['path']])) {
                continue;
            }
            $side = (string)($op['side_effect'] ?? 'read');
            if ($side !== 'read' && $side !== 'write') {
                $method = strtoupper((string)($op['method'] ?? 'GET'));
                $side = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? 'write' : 'read';
            }
            $params = self::parametersForOp($op);
            $desc = (string)($op['description'] ?? $op['id']);
            if ($side === 'write') {
                // Wording matters: models otherwise wait for the user to type "Confirm"
                // instead of calling the tool (UI buttons appear after the call).
                $desc .= ' [CALL NOW to queue; UI shows Confirm/Cancel — do not wait for the user to type Confirm]';
            }
            $item = [
                'id' => (string)$op['id'],
                'method' => (string)$op['method'],
                'path' => (string)$op['path'],
                'permission' => $perm,
                'description' => $desc,
                'side_effect' => $side,
                'parameters' => $params,
                'function_name' => self::opIdToFunctionName((string)$op['id']),
                'module' => (string)($op['module'] ?? ''),
            ];
            if ($cap !== '') {
                $item['capability'] = $cap;
            }
            $out[] = $item;
        }
        usort($out, static function (array $a, array $b): int {
            return strcmp($a['id'], $b['id']);
        });
        // Callers outside the staff UI (OAuth/MCP bearer) may narrow the catalog; listeners return the payload.
        $filtered = EventBus::emit('assistant.tools.catalog', ['ops' => $out]);
        if (is_array($filtered) && is_array($filtered['ops'] ?? null)) {
            $out = array_values($filtered['ops']);
        }
        return $out;
    }

    /**
     * Tools that may be shown to the model of this LLM profile (hook `assistant.tools.model`). What the
     * model is not offered it cannot call, so results of such tools never reach it either.
     *
     * @param list<array<string,mixed>> $ops
     * @return list<array<string,mixed>>
     */
    public static function forModel(array $ops, ?string $profile): array
    {
        $r = EventBus::emit('assistant.tools.model', ['ops' => $ops, 'profile' => $profile]);

        return is_array($r) && is_array($r['ops'] ?? null) ? array_values($r['ops']) : $ops;
    }

    /**
     * Narrow ops to a named profile (finance = fin-director toolkit).
     *
     * @param list<array<string,mixed>> $ops
     * @return list<array<string,mixed>>
     */
    public static function filterByProfile(array $ops, string $profile): array
    {
        $profile = strtolower(trim($profile));
        if ($profile === '' || $profile === 'all' || $profile === 'full') {
            return $ops;
        }
        if ($profile !== 'finance') {
            return $ops;
        }
        $allow = array_fill_keys(self::PROFILE_FINANCE_MODULES, true);
        $out = [];
        foreach ($ops as $op) {
            $mod = (string)($op['module'] ?? '');
            if ($mod !== '' && isset($allow[$mod])) {
                $out[] = $op;
                continue;
            }
            // Prefix fallback when module key missing on older ops.
            $id = (string)($op['id'] ?? '');
            foreach (self::PROFILE_FINANCE_MODULES as $m) {
                if ($id === $m || str_starts_with($id, $m . '.')) {
                    $out[] = $op;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * OpenAI-style tools array for chat completions.
     *
     * @param list<array<string,mixed>>|null $ops
     * @return list<array{type:string,function:array<string,mixed>}>
     */
    public static function toLlmTools(?array $ops = null): array
    {
        $ops = $ops ?? self::availableOps();
        $tools = [];
        foreach ($ops as $op) {
            $params = $op['parameters'];
            if (!is_array($params)) {
                $params = self::defaultParameters();
            }
            if (isset($params['properties']) && is_array($params['properties']) && $params['properties'] === []) {
                $params['properties'] = new stdClass();
            }
            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => $op['function_name'],
                    'description' => $op['description'],
                    'parameters' => $params,
                ],
            ];
        }
        return $tools;
    }

    /** @return array<string,array<string,mixed>> function_name => op row */
    public static function indexByFunctionName(?array $ops = null): array
    {
        $ops = $ops ?? self::availableOps();
        $map = [];
        foreach ($ops as $op) {
            $map[(string)$op['function_name']] = $op;
        }
        return $map;
    }

    public static function opIdToFunctionName(string $opId): string
    {
        $name = str_replace('.', '__', $opId);
        $name = preg_replace('/[^a-zA-Z0-9_-]/', '_', $name) ?? $name;
        if (strlen($name) > 64) {
            $name = substr($name, 0, 64);
        }
        return $name;
    }

    public static function functionNameToOpId(string $name): string
    {
        return str_replace('__', '.', $name);
    }

    /**
     * Dispatch agent.op in-process (same page handler, AgentHttp JSON capture).
     *
     * @param array<string,mixed> $args
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function invoke(string $opId, array $args): array
    {
        $opMeta = null;
        foreach (self::availableOps() as $op) {
            if ($op['id'] === $opId) {
                $opMeta = $op;
                break;
            }
        }
        $opMeta = $opMeta ?? AssistantConnections::find($opId);
        if ($opMeta === null) {
            return ['ok' => false, 'data' => null, 'error' => 'Tool not permitted or unknown: ' . $opId];
        }

        return self::invokeOpMeta($opMeta, $args);
    }

    /**
     * Invoke using a prebuilt op row (e.g. group draft catalog).
     * dispatchOp enforces capability always; permission unless group_draft + read_unrestricted.
     *
     * @param array<string,mixed> $opMeta
     * @param array<string,mixed> $args
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function invokeOpMeta(array $opMeta, array $args): array
    {
        $opId = (string)($opMeta['id'] ?? '');
        if ($opId === '') {
            return ['ok' => false, 'data' => null, 'error' => 'Tool meta missing id'];
        }
        $guard = EventBus::emit('assistant.tool.guard', ['op' => $opMeta, 'allow' => true, 'error' => '']);
        if (is_array($guard) && empty($guard['allow'])) {
            return ['ok' => false, 'data' => null, 'error' => (string)($guard['error'] ?? '') !== '' ? (string)$guard['error'] : 'Tool not permitted: ' . $opId];
        }
        $t0 = microtime(true);
        try {
            $args = self::normalizeArgs($opId, $args);
            $res = isset($opMeta['remote']) ? AssistantConnections::call($opMeta, $args) : self::dispatchOp($opMeta, $args);
        } catch (Throwable $e) {
            $res = ['ok' => false, 'data' => null, 'error' => t('assistant.err.invoke') . ': ' . $e->getMessage()];
        }
        self::emitToolExecuted($opMeta, $args, $res, (int)round((microtime(true) - $t0) * 1000));
        return $res;
    }

    /**
     * Soft hook `agent.tool.executed` after every in-process tool call (assistant chat + MCP).
     * Payload carries argument keys only (never values). Listener failures never break the call.
     *
     * @param array<string,mixed> $opMeta
     * @param array<string,mixed> $args
     * @param array{ok:bool,data:?array,error:string} $res
     */
    private static function emitToolExecuted(array $opMeta, array $args, array $res, int $durationMs): void
    {
        try {
            $oauth = class_exists('BearerAuth', false) ? BearerAuth::current() : null;
            EventBus::emit('agent.tool.executed', [
                'op_id' => (string)($opMeta['id'] ?? ''),
                'method' => strtoupper((string)($opMeta['method'] ?? '')),
                'path' => (string)($opMeta['path'] ?? ''),
                'side_effect' => (string)($opMeta['side_effect'] ?? 'read'),
                'ok' => !empty($res['ok']),
                'error' => (string)($res['error'] ?? ''),
                'user_id' => Auth::userId(),
                'channel' => is_array($oauth) ? 'mcp' : (!empty($opMeta['group_draft']) ? 'assistant_group' : 'assistant'),
                'client_id' => is_array($oauth) ? (string)($oauth['client_id'] ?? '') : '',
                'scope' => is_array($oauth) ? (string)($oauth['scope'] ?? '') : '',
                'arg_keys' => array_map('strval', array_keys($args)),
                'duration_ms' => max(0, $durationMs),
            ]);
        } catch (Throwable $e) {
            // Journaling must never break a tool call.
        }
    }

    /**
     * Resolve op from a provided catalog, then dispatch (see dispatchOp Auth gates).
     *
     * @param list<array<string,mixed>> $ops
     * @param array<string,mixed> $args
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function invokeFromOps(string $opId, array $args, array $ops): array
    {
        foreach ($ops as $op) {
            if (is_array($op) && (string)($op['id'] ?? '') === $opId) {
                return self::invokeOpMeta($op, $args);
            }
        }
        return ['ok' => false, 'data' => null, 'error' => 'Tool not permitted or unknown: ' . $opId];
    }

    /**
     * Fill implied form actions for known write ops (LLM often omits action=delete|copy).
     * Also map common path-id aliases (event_id → id) when `id` is empty.
     *
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public static function normalizeArgs(string $opId, array $args): array
    {
        if ($opId !== '' && preg_match('/\.delete$/i', $opId) && trim((string)($args['action'] ?? '')) === '') {
            $args['action'] = 'delete';
        }
        if ($opId !== '' && preg_match('/\.revoke$/i', $opId) && trim((string)($args['action'] ?? '')) === '') {
            $args['action'] = 'revoke';
        }
        if ($opId !== '' && preg_match('/\.grant$/i', $opId) && trim((string)($args['action'] ?? '')) === '') {
            $args['action'] = 'grant';
        }
        if ($opId !== '' && preg_match('/\.copy$/i', $opId) && trim((string)($args['action'] ?? '')) === '') {
            $args['action'] = 'copy';
        }
        if ($opId !== '' && preg_match('/\.publish$/i', $opId) && trim((string)($args['action'] ?? '')) === '') {
            $args['action'] = 'publish';
        }
        $idEmpty = !array_key_exists('id', $args) || $args['id'] === '' || $args['id'] === null;
        if ($idEmpty) {
            foreach (['event_id', 'eventId', 'ID'] as $alt) {
                if (!array_key_exists($alt, $args)) {
                    continue;
                }
                if ($args[$alt] === '' || $args[$alt] === null) {
                    continue;
                }
                $args['id'] = $args[$alt];
                break;
            }
        }
        return $args;
    }

    /**
     * Path placeholders in op.path that are missing/empty in args.
     *
     * @param array<string,mixed> $op
     * @param array<string,mixed> $args
     * @return list<string>
     */
    public static function missingPathArgs(array $op, array $args): array
    {
        $path = (string)($op['path'] ?? '');
        $missing = [];
        if ($path === '' || !preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $path, $m)) {
            return $missing;
        }
        foreach ($m[1] as $name) {
            if (!array_key_exists($name, $args) || $args[$name] === '' || $args[$name] === null) {
                $missing[] = $name;
            }
        }
        return $missing;
    }

    /**
     * JSON-schema parameters for an agent.op (path placeholders → required properties).
     *
     * @param array<string,mixed> $op
     * @return array<string,mixed>
     */
    public static function parametersForOp(array $op): array
    {
        return self::buildParameters($op);
    }

    /**
     * @param array<string,mixed> $op
     * @param array<string,mixed> $args
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function dispatchOp(array $op, array $args): array
    {
        $pattern = (string)$op['path'];
        $method = strtoupper((string)$op['method']);
        $pathArgs = [];
        $queryArgs = $args;
        if (preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $pattern, $m)) {
            foreach ($m[1] as $name) {
                if (!array_key_exists($name, $args)) {
                    return ['ok' => false, 'data' => null, 'error' => "Missing path argument: {$name}"];
                }
                $pathArgs[$name] = $args[$name];
                unset($queryArgs[$name]);
            }
        }

        $resolved = Router::resolvePattern($pattern, $pathArgs);
        if ($resolved === null) {
            return ['ok' => false, 'data' => null, 'error' => 'Route not registered: ' . $pattern];
        }
        $route = $resolved['route'];
        $handler = $route['handler'] ?? null;
        if (!is_callable($handler)) {
            return ['ok' => false, 'data' => null, 'error' => 'Route has no handler: ' . $pattern];
        }

        // Same gates as Router::dispatch. Group drafts may skip permission when
        // assistant_groups.group_read_unrestricted=1 (allowlist is the gate; writes still confirm).
        $perm = $route['permission'] ?? null;
        $skipPerm = !empty($op['group_draft'])
            && class_exists('AssistantGroupsConfig', false)
            && AssistantGroupsConfig::readUnrestricted();
        if (is_string($perm) && $perm !== '' && !$skipPerm && !Auth::can($perm)) {
            return ['ok' => false, 'data' => null, 'error' => 'Missing permission: ' . $perm];
        }
        $cap = $route['capability'] ?? null;
        if (is_string($cap) && $cap !== '' && !Auth::capability($cap)) {
            return ['ok' => false, 'data' => null, 'error' => 'Missing capability: ' . $cap];
        }

        $bag = [];
        foreach ($queryArgs as $k => $v) {
            $key = (string)$k;
            if (is_bool($v)) {
                $bag[$key] = $v ? '1' : '';
            } elseif (is_int($v) || is_float($v)) {
                $bag[$key] = (string)$v;
            } elseif ($v === null) {
                $bag[$key] = '';
            } elseif (is_string($v)) {
                $bag[$key] = $v;
            } else {
                // Keep arrays for pages that read structured $_POST (LLM-style bodies).
                $bag[$key] = $v;
            }
        }

        $prevGet = $_GET;
        $prevPost = $_POST;
        $prevRequest = $_REQUEST;
        $prevServer = $_SERVER;

        $_GET = $bag;
        $_GET['format'] = 'json';
        if ($method === 'GET' || $method === 'HEAD') {
            $_POST = [];
        } else {
            $_POST = $bag;
            $_POST['format'] = 'json';
        }
        $_REQUEST = array_merge($_GET, $_POST);
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        // Pages branch on request_path() (e.g. news_edit: /news/new vs /news/{id}/edit).
        // Expose the concrete route path, not the MCP endpoint, so in-process dispatch matches HTTP.
        $queryString = $method === 'GET' || $method === 'HEAD'
            ? http_build_query(array_filter($bag, static fn ($v): bool => is_scalar($v)))
            : '';
        $_SERVER['REQUEST_URI'] = self::concreteRequestUri($pattern, $pathArgs)
            . ($queryString !== '' ? '?' . $queryString : '');
        $_SERVER['QUERY_STRING'] = $queryString;

        // Outer MCP request body (JSON-RPC envelope) must not leak into the tool handler:
        // expose exactly the arguments we dispatch, restore the previous value afterwards.
        $prevRawBody = $GLOBALS['FREESAAS_RAW_BODY_OVERRIDE'] ?? null;
        $GLOBALS['FREESAAS_RAW_BODY_OVERRIDE'] = ($method === 'GET' || $method === 'HEAD')
            ? ''
            : (string)json_encode($bag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $captured = AgentHttp::capture(static function () use ($handler, $resolved): void {
                Router::invokeHandler($handler, $resolved['params'], $resolved['route'], $resolved['pattern']);
            });
        } finally {
            if ($prevRawBody === null) {
                unset($GLOBALS['FREESAAS_RAW_BODY_OVERRIDE']);
            } else {
                $GLOBALS['FREESAAS_RAW_BODY_OVERRIDE'] = $prevRawBody;
            }
        }

        $_GET = $prevGet;
        $_POST = $prevPost;
        $_REQUEST = $prevRequest;
        $_SERVER = $prevServer;

        if (!$captured['ok'] || !is_array($captured['payload'])) {
            return [
                'ok' => false,
                'data' => is_array($captured['payload']) ? $captured['payload'] : null,
                'error' => $captured['error'] !== '' ? $captured['error'] : 'Tool invoke failed',
            ];
        }
        $payload = $captured['payload'];
        if (!array_key_exists('ok', $payload)) {
            $payload = ['ok' => true] + $payload;
        }
        return [
            'ok' => !empty($payload['ok']),
            'data' => $payload,
            'error' => !empty($payload['ok']) ? '' : (string)($payload['error'] ?? 'error'),
        ];
    }

    /**
     * @param array<string,mixed> $op
     * @return array<string,mixed>
     */
    private static function buildParameters(array $op): array
    {
        $params = is_array($op['parameters'] ?? null) ? $op['parameters'] : null;
        if ($params === null) {
            $params = [
                'type' => 'object',
                'properties' => [],
                'additionalProperties' => true,
            ];
        }
        if (!isset($params['type'])) {
            $params['type'] = 'object';
        }
        if (!isset($params['properties']) || !is_array($params['properties'])) {
            $params['properties'] = [];
        }
        $path = (string)($op['path'] ?? '');
        if (preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $path, $m)) {
            foreach ($m[1] as $name) {
                if (!isset($params['properties'][$name])) {
                    $params['properties'][$name] = [
                        'type' => 'string',
                        'description' => 'Path parameter {' . $name . '}',
                    ];
                }
            }
            $required = isset($params['required']) && is_array($params['required']) ? $params['required'] : [];
            foreach ($m[1] as $name) {
                if (!in_array($name, $required, true)) {
                    $required[] = $name;
                }
            }
            $params['required'] = $required;
        }
        if ($params['properties'] === [] && empty($params['additionalProperties'])) {
            $params['additionalProperties'] = true;
        }
        return $params;
    }

    /**
     * Route pattern with {placeholders} replaced by rawurlencoded path args (e.g. /news/{id}/edit → /news/7/edit).
     *
     * @param array<string,mixed> $pathArgs
     */
    private static function concreteRequestUri(string $pattern, array $pathArgs): string
    {
        $uri = preg_replace_callback(
            '/\{\*?([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            static function (array $m) use ($pathArgs): string {
                $v = $pathArgs[$m[1]] ?? '';
                return str_replace('%2F', '/', rawurlencode(is_scalar($v) ? (string)$v : ''));
            },
            $pattern
        );
        return is_string($uri) && $uri !== '' ? $uri : '/';
    }

    /** @return array<string,mixed> */
    private static function defaultParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => new stdClass(),
            'additionalProperties' => true,
        ];
    }

    /**
     * Virtual tools for truncated (page-chat) catalogs: browse + unlock more ops mid-run.
     * Not agent.ops — harness-only; never go through AgentHttp.
     *
     * @return list<array<string,mixed>>
     */
    public static function metaCatalogOps(): array
    {
        $modulesDesc = t('assistant.tool.meta.modules');
        $listDesc = t('assistant.tool.meta.list');
        $unlockDesc = t('assistant.tool.meta.unlock');
        if ($modulesDesc === '' || $modulesDesc === 'assistant.tool.meta.modules') {
            $modulesDesc = 'List modules that have tools for this user (counts). Use before unlocking when page tools are incomplete.';
        }
        if ($listDesc === '' || $listDesc === 'assistant.tool.meta.list') {
            $listDesc = 'List tool ids for a module or search q. Hierarchy step after modules.';
        }
        if ($unlockDesc === '' || $unlockDesc === 'assistant.tool.meta.unlock') {
            $unlockDesc = 'Unlock more tools for THIS turn (module id, prefix.*, or exact ids). Then CALL those tools.';
        }
        return [
            [
                'id' => 'assistant.tools.modules',
                'method' => 'GET',
                'path' => '',
                'permission' => '',
                'description' => $modulesDesc,
                'side_effect' => 'read',
                'parameters' => [
                    'type' => 'object',
                    'properties' => new stdClass(),
                    'additionalProperties' => false,
                ],
                'function_name' => self::opIdToFunctionName('assistant.tools.modules'),
                'module' => 'assistant',
                'meta' => true,
            ],
            [
                'id' => 'assistant.tools.list',
                'method' => 'GET',
                'path' => '',
                'permission' => '',
                'description' => $listDesc,
                'side_effect' => 'read',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'module' => [
                            'type' => 'string',
                            'description' => 'Module id (e.g. core, payments, finance)',
                        ],
                        'q' => [
                            'type' => 'string',
                            'description' => 'Optional substring filter on tool id/description',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                'function_name' => self::opIdToFunctionName('assistant.tools.list'),
                'module' => 'assistant',
                'meta' => true,
            ],
            [
                'id' => 'assistant.tools.unlock',
                'method' => 'POST',
                'path' => '',
                'permission' => '',
                'description' => $unlockDesc,
                'side_effect' => 'read',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'allow' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'Rules: module id, "prefix.*", or exact tool id (e.g. core.users.*, payments)',
                        ],
                        'module' => [
                            'type' => 'string',
                            'description' => 'Shorthand: unlock all tools of this module',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                'function_name' => self::opIdToFunctionName('assistant.tools.unlock'),
                'module' => 'assistant',
                'meta' => true,
            ],
        ];
    }

    public static function isMetaOpId(string $opId): bool
    {
        return $opId === 'assistant.tools.modules'
            || $opId === 'assistant.tools.list'
            || $opId === 'assistant.tools.unlock';
    }

    /**
     * @param list<array<string,mixed>> $activeOps current LLM catalog (mutated on unlock)
     * @param list<array<string,mixed>> $fullOps all ops permitted for this user
     * @param array<string,mixed> $args
     * @return array{ok:bool,data:?array,error:string,unlocked?:list<string>}|null null if not a meta op
     */
    public static function invokeMeta(string $opId, array $args, array &$activeOps, array $fullOps): ?array
    {
        if (!self::isMetaOpId($opId)) {
            return null;
        }
        if ($opId === 'assistant.tools.modules') {
            return ['ok' => true, 'data' => self::catalogModules($fullOps), 'error' => ''];
        }
        if ($opId === 'assistant.tools.list') {
            return ['ok' => true, 'data' => self::catalogList($fullOps, $args), 'error' => ''];
        }
        // unlock
        $allow = [];
        if (isset($args['allow']) && is_array($args['allow'])) {
            foreach ($args['allow'] as $r) {
                $r = trim((string)$r);
                if ($r !== '') {
                    $allow[] = $r;
                }
            }
        }
        $module = trim((string)($args['module'] ?? ''));
        // module= is shorthand only when allow[] omitted — avoid unlocking all of core when
        // the model already passed allow=["core.users.*"].
        if ($module !== '' && $allow === []) {
            $allow[] = $module . '.*';
        }
        if ($allow === []) {
            return [
                'ok' => false,
                'data' => null,
                'error' => 'Pass allow[] (ids / prefix.*) or module',
            ];
        }
        $extra = class_exists('AssistantEval', false)
            ? AssistantEval::filterOps($fullOps, $allow)
            : [];
        if ($extra === []) {
            return [
                'ok' => false,
                'data' => [
                    'unlocked' => [],
                    'hint' => 'No matching tools (wrong id/module or no permission)',
                ],
                'error' => 'No tools matched allow rules',
            ];
        }
        $have = [];
        foreach ($activeOps as $op) {
            if (is_array($op) && isset($op['id'])) {
                $have[(string)$op['id']] = true;
            }
        }
        if (count($extra) > self::MAX_UNLOCK) {
            return ['ok' => false, 'data' => ['matched' => count($extra)], 'error' => 'Too many tools at once: name the module or exact ids, assistant.tools.list(module=…, q=…) helps to find them'];
        }
        $added = [];
        $new = [];
        foreach ($extra as $op) {
            if (!is_array($op)) {
                continue;
            }
            $id = (string)($op['id'] ?? '');
            if ($id === '' || isset($have[$id]) || !empty($op['meta'])) {
                continue;
            }
            $activeOps[] = $op;
            $have[$id] = true;
            $added[] = $id;
            $new[] = $op;
        }
        sort($added);
        $hints = AssistantConnections::hints($new);
        return [
            'ok' => true,
            'data' => [
                'unlocked' => $added,
                'active_tool_count' => count(array_filter(
                    $activeOps,
                    static function ($o): bool {
                        return is_array($o) && empty($o['meta']);
                    }
                )),
                'hint' => $added === []
                    ? 'Those tools were already active — CALL them now'
                    : 'Tools unlocked for this turn — CALL them now (do not ask the user to open another screen)',
            ] + ($hints !== '' ? ['rules' => $hints] : []),
            'error' => '',
            'unlocked' => $added,
        ];
    }

    /**
     * Names of all tools for the prompt, one line per module: `wellness (title): food_diary.create, food_diary.list`.
     * A big installation gets only modules with counts; names are then listed by assistant.tools.list.
     *
     * @param list<array<string,mixed>> $ops
     */
    public static function index(array $ops, int $maxChars = 12000): string
    {
        $names = [];
        foreach ($ops as $op) {
            // Tools of connected installations are described by AssistantConnections::prompt().
            if (empty($op['meta']) && !isset($op['remote'])) {
                [$prefix, $name] = explode('.', (string)$op['id'], 2) + [1 => ''];
                $names[$prefix][] = $name !== '' ? $name : $prefix;
            }
        }
        ksort($names);
        $full = [];
        $short = [];
        foreach ($names as $prefix => $list) {
            $title = t((string)(ModuleManager::get($prefix)['name'] ?? $prefix));
            sort($list);
            $full[] = "{$prefix} ({$title}): " . implode(', ', $list);
            $short[] = "{$prefix} ({$title}): " . count($list);
        }
        $text = implode("\n", $full);

        return mb_strlen($text, 'UTF-8') <= $maxChars ? $text : implode("\n", $short);
    }

    /**
     * Rules for assistant.tools.unlock that load again what a turn has used: `wellness.food_diary` covers its reads and writes.
     *
     * @param list<array<string,mixed>> $trace tool_trace of the harness
     * @return list<string>
     */
    public static function usedGroups(array $trace): array
    {
        $out = [];
        foreach ($trace as $x) {
            $id = (string)($x['op_id'] ?? '');
            if ($id !== '' && $id[0] !== '_' && !self::isMetaOpId($id) && in_array($x['status'] ?? '', ['ok', 'pending'], true)) {
                $out[implode('.', array_slice(explode('.', $id), 0, AssistantConnections::of($id) !== null ? 3 : 2))] = true;
            }
        }

        return array_slice(array_keys($out), 0, 4);
    }

    /**
     * Merge meta catalog tools into an active catalog (dedupe by id).
     *
     * @param list<array<string,mixed>> $ops
     * @return list<array<string,mixed>>
     */
    public static function withMetaCatalog(array $ops): array
    {
        $have = [];
        foreach ($ops as $op) {
            if (is_array($op) && isset($op['id'])) {
                $have[(string)$op['id']] = true;
            }
        }
        foreach (self::metaCatalogOps() as $meta) {
            $id = (string)($meta['id'] ?? '');
            if ($id === '' || isset($have[$id])) {
                continue;
            }
            $ops[] = $meta;
            $have[$id] = true;
        }
        return array_values($ops);
    }

    /**
     * @param list<array<string,mixed>> $fullOps
     * @return array{modules:list<array{id:string,count:int,examples:list<string>}>}
     */
    private static function catalogModules(array $fullOps): array
    {
        $counts = [];
        $examples = [];
        foreach ($fullOps as $op) {
            if (!is_array($op) || !empty($op['meta'])) {
                continue;
            }
            $mod = trim((string)($op['module'] ?? ''));
            if ($mod === '') {
                $id = (string)($op['id'] ?? '');
                $mod = $id !== '' && strpos($id, '.') !== false
                    ? explode('.', $id, 2)[0]
                    : 'other';
            }
            if (!isset($counts[$mod])) {
                $counts[$mod] = 0;
                $examples[$mod] = [];
            }
            $counts[$mod]++;
            if (count($examples[$mod]) < 4) {
                $examples[$mod][] = (string)($op['id'] ?? '');
            }
        }
        ksort($counts);
        $modules = [];
        foreach ($counts as $id => $n) {
            $modules[] = [
                'id' => $id,
                'count' => $n,
                'examples' => $examples[$id] ?? [],
            ];
        }
        return [
            'modules' => $modules,
            'hint' => 'Next: assistant.tools.list(module=…) then assistant.tools.unlock(module=…) or allow=["mod.*"]',
        ];
    }

    /**
     * @param list<array<string,mixed>> $fullOps
     * @param array<string,mixed> $args
     * @return array{tools:list<array{id:string,side_effect:string,description:string}>,truncated:bool}
     */
    private static function catalogList(array $fullOps, array $args): array
    {
        $module = trim((string)($args['module'] ?? ''));
        $qRaw = trim((string)($args['q'] ?? ''));
        $q = function_exists('mb_strtolower')
            ? mb_strtolower($qRaw, 'UTF-8')
            : strtolower($qRaw);
        $out = [];
        foreach ($fullOps as $op) {
            if (!is_array($op) || !empty($op['meta'])) {
                continue;
            }
            $id = (string)($op['id'] ?? '');
            $mod = trim((string)($op['module'] ?? ''));
            if ($mod === '' && $id !== '' && strpos($id, '.') !== false) {
                $mod = explode('.', $id, 2)[0];
            }
            if ($module !== '' && $mod !== $module && strpos($id, $module . '.') !== 0) {
                continue;
            }
            $desc = (string)($op['description'] ?? '');
            if ($q !== '') {
                $hay = $id . ' ' . $desc;
                $hay = function_exists('mb_strtolower')
                    ? mb_strtolower($hay, 'UTF-8')
                    : strtolower($hay);
                if (strpos($hay, $q) === false) {
                    continue;
                }
            }
            // Strip long write suffix for catalog brevity
            $short = preg_replace('/\s*\[CALL NOW.*$/u', '', $desc) ?? $desc;
            if (function_exists('mb_substr') && mb_strlen($short) > 120) {
                $short = mb_substr($short, 0, 117) . '…';
            } elseif (strlen($short) > 120) {
                $short = substr($short, 0, 117) . '…';
            }
            $out[] = [
                'id' => $id,
                'side_effect' => (string)($op['side_effect'] ?? 'read'),
                'description' => $short,
            ];
            if (count($out) >= 80) {
                break;
            }
        }
        return [
            'tools' => $out,
            'truncated' => count($out) >= 80,
            'hint' => 'Unlock with assistant.tools.unlock(allow=["exact.id","mod.*"]) then CALL',
        ];
    }
}
