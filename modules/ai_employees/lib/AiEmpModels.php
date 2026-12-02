<?php
declare(strict_types=1);

/**
 * Manager MCP: list/get/set employee inference defaults + OpenRouter catalog (no secrets).
 */
final class AiEmpModels
{
    private const OR_MODELS_URL = 'https://openrouter.ai/api/v1/models';
    private const CACHE_TTL = 3600;

    /**
     * @return array{
     *   configured_providers:list<array{id:string,label:string}>,
     *   openrouter:array{ok:bool,error?:string,models?:list<array<string,mixed>>,cached_at?:int}
     * }
     */
    public static function listCatalog(): array
    {
        AiEmpOps::requireManage();
        $configured = [
            ['id' => 'openrouter', 'label' => 'OpenRouter'],
            ['id' => 'kimi-coding', 'label' => 'Kimi Coding'],
            ['id' => 'custom', 'label' => 'OpenAI-compatible (custom)'],
        ];
        $key = AiEmpConfig::openrouterApiKey();
        if ($key === '') {
            return [
                'configured_providers' => $configured,
                'openrouter' => ['ok' => false, 'error' => 'openrouter_not_configured'],
            ];
        }
        $cached = self::readCache();
        if ($cached !== null) {
            return [
                'configured_providers' => $configured,
                'openrouter' => [
                    'ok' => true,
                    'models' => $cached['models'],
                    'cached_at' => $cached['cached_at'],
                ],
            ];
        }
        $fetched = self::fetchOpenRouter($key);
        if (!$fetched['ok']) {
            $err = ['ok' => false, 'error' => (string)($fetched['error'] ?? 'fetch_failed')];
            if (isset($fetched['http'])) {
                $err['http'] = (int)$fetched['http'];
            }
            if (isset($fetched['detail']) && (string)$fetched['detail'] !== '') {
                $err['detail'] = (string)$fetched['detail'];
            }
            return [
                'configured_providers' => $configured,
                'openrouter' => $err,
            ];
        }
        self::writeCache($fetched['models']);
        return [
            'configured_providers' => $configured,
            'openrouter' => [
                'ok' => true,
                'models' => $fetched['models'],
                'cached_at' => AiEmpSupport::now(),
            ],
        ];
    }

    /**
     * @return array{
     *   employee_id:int,
     *   inference:array<string,mixed>,
     *   last_used:array<string,mixed>|null
     * }
     */
    public static function get(int $employeeId): array
    {
        AiEmpOps::requireManage();
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        $inference = AiEmpInference::fromEmployee($emp);
        $runtime = AiEmpSupport::decode((string)($emp['RUNTIME_META_JSON'] ?? ''));
        $lastUsed = null;
        if (Database::tableExists('base_ai_emp_task_usage')) {
            $st = Database::pdo()->prepare(
                'SELECT PROVIDER, MODEL, REQUESTED_PROVIDER, REQUESTED_MODEL, CREATED_AT
                 FROM base_ai_emp_task_usage WHERE EMPLOYEE_ID = ? ORDER BY ID DESC LIMIT 1'
            );
            $st->execute([$employeeId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $lastUsed = [
                    'provider' => (string)$row['PROVIDER'],
                    'model' => (string)$row['MODEL'],
                    'requested_provider' => (string)($row['REQUESTED_PROVIDER'] ?? ''),
                    'requested_model' => (string)($row['REQUESTED_MODEL'] ?? ''),
                    'at' => (int)$row['CREATED_AT'],
                ];
            }
        }
        if ($lastUsed === null && is_array($runtime['model'] ?? null)) {
            $lastUsed = [
                'provider' => (string)($runtime['model']['provider'] ?? ''),
                'model' => (string)($runtime['model']['id'] ?? $runtime['model']['model'] ?? ''),
                'requested_provider' => '',
                'requested_model' => '',
                'at' => (int)($emp['LAST_ACTIVE_AT'] ?? 0),
            ];
        }
        return [
            'employee_id' => $employeeId,
            'inference' => $inference,
            'last_used' => $lastUsed,
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{ok:true,inference:array<string,mixed>}
     */
    public static function set(int $employeeId, array $input, int $actorUserId): array
    {
        AiEmpOps::requireManage();
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        if (!Database::columnExists('base_ai_employees', 'INFERENCE_JSON')) {
            throw new AiEmpException('inference_schema_missing', 503);
        }
        $next = AiEmpInference::fromInput($input);
        // Partial patch: merge onto existing unless replace=1
        if (!AiEmpSupport::bool($input['replace'] ?? false)) {
            $next = AiEmpInference::merge(AiEmpInference::fromEmployee($emp), $next);
        }
        Database::pdo()->prepare(
            'UPDATE base_ai_employees SET INFERENCE_JSON = ?, UPDATED_AT = ? WHERE ID = ?'
        )->execute([AiEmpSupport::json($next), AiEmpSupport::now(), $employeeId]);
        AiEmpJournal::add(
            $employeeId,
            'state_note',
            'Inference defaults updated',
            'provider=' . (string)($next['provider'] ?? '') . ' model=' . (string)($next['model'] ?? ''),
            '',
            0,
            $actorUserId
        );
        return ['ok' => true, 'inference' => $next];
    }

    /**
     * @return array{ok:bool,models?:list<array<string,mixed>>,error?:string,http?:int}
     */
    private static function fetchOpenRouter(string $apiKey): array
    {
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $apiKey,
            'User-Agent: FreeSaaS-ai_employees/1.0',
            'HTTP-Referer: https://freesaas.ru',
            'X-Title: FreeSaaS ai_employees models.list',
        ];
        $raw = '';
        $http = 0;
        if (class_exists('SafeHttp', false)) {
            // Catalog is ~1MB; allow up to 5MB, 45s (shared hosting can be slow outbound).
            $res = SafeHttp::get(self::OR_MODELS_URL, 5 * 1024 * 1024, 45, 2, $headers);
            $http = (int)($res['http'] ?? 0);
            if (empty($res['ok'])) {
                return [
                    'ok' => false,
                    'error' => 'openrouter_unreachable',
                    'http' => $http,
                    'detail' => AiEmpSupport::str((string)($res['error'] ?? ''), 200),
                ];
            }
            $raw = (string)($res['body'] ?? '');
        } else {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => implode("\r\n", $headers) . "\r\n",
                    'timeout' => 45,
                    'ignore_errors' => true,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $fetched = @file_get_contents(self::OR_MODELS_URL, false, $ctx);
            if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string)$http_response_header[0], $m)) {
                $http = (int)$m[1];
            }
            if ($fetched === false || $fetched === '') {
                return ['ok' => false, 'error' => 'openrouter_unreachable', 'http' => $http];
            }
            $raw = $fetched;
        }
        if ($http >= 400) {
            return [
                'ok' => false,
                'error' => 'openrouter_http_' . $http,
                'http' => $http,
                'detail' => AiEmpSupport::str(substr($raw, 0, 180), 180),
            ];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'error' => 'openrouter_bad_response',
                'http' => $http,
                'detail' => 'json_decode_failed:' . AiEmpSupport::str(substr($raw, 0, 120), 120),
            ];
        }
        // OpenRouter returns {data:[...]} ; tolerate a bare list.
        $rows = null;
        if (is_array($decoded['data'] ?? null)) {
            $rows = $decoded['data'];
        } elseif (array_is_list($decoded) && $decoded !== [] && is_array($decoded[0] ?? null)) {
            $rows = $decoded;
        }
        if (!is_array($rows)) {
            $errMsg = '';
            if (is_array($decoded['error'] ?? null)) {
                $errMsg = (string)($decoded['error']['message'] ?? json_encode($decoded['error']));
            } elseif (isset($decoded['error'])) {
                $errMsg = (string)$decoded['error'];
            }
            return [
                'ok' => false,
                'error' => 'openrouter_bad_response',
                'http' => $http,
                'detail' => AiEmpSupport::str($errMsg !== '' ? $errMsg : ('keys:' . implode(',', array_keys($decoded))), 200),
            ];
        }
        $models = [];
        foreach ($rows as $m) {
            if (!is_array($m)) {
                continue;
            }
            $id = AiEmpSupport::str((string)($m['id'] ?? ''), 128);
            if ($id === '') {
                continue;
            }
            $pricing = is_array($m['pricing'] ?? null) ? $m['pricing'] : [];
            $arch = is_array($m['architecture'] ?? null) ? $m['architecture'] : [];
            $supported = is_array($m['supported_parameters'] ?? null) ? $m['supported_parameters'] : [];
            $toolCalling = in_array('tools', $supported, true)
                || in_array('tool_choice', $supported, true)
                || !empty($arch['modality']);
            $models[] = [
                'id' => $id,
                'name' => AiEmpSupport::str((string)($m['name'] ?? $id), 255),
                'context_length' => (int)($m['context_length'] ?? 0),
                'pricing' => [
                    'prompt' => isset($pricing['prompt']) ? (string)$pricing['prompt'] : null,
                    'completion' => isset($pricing['completion']) ? (string)$pricing['completion'] : null,
                ],
                'supported_parameters' => array_values(array_map('strval', $supported)),
                'tool_calling' => $toolCalling,
            ];
            if (count($models) >= 500) {
                break;
            }
        }
        return ['ok' => true, 'models' => $models];
    }

    /** @return array{models:list<array<string,mixed>>,cached_at:int}|null */
    private static function readCache(): ?array
    {
        $path = self::cachePath();
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $d = json_decode($raw, true);
        if (!is_array($d) || !is_array($d['models'] ?? null)) {
            return null;
        }
        $at = (int)($d['cached_at'] ?? 0);
        if ($at < 1 || (AiEmpSupport::now() - $at) > self::CACHE_TTL) {
            return null;
        }
        return ['models' => $d['models'], 'cached_at' => $at];
    }

    /** @param list<array<string,mixed>> $models */
    private static function writeCache(array $models): void
    {
        $path = self::cachePath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        @file_put_contents(
            $path,
            AiEmpSupport::json(['cached_at' => AiEmpSupport::now(), 'models' => $models])
        );
    }

    private static function cachePath(): string
    {
        return base_path('var/cache/ai_employees_openrouter_models.json');
    }
}
