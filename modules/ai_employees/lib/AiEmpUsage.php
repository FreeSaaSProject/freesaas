<?php
declare(strict_types=1);

/**
 * Runtime-reported token usage per task attempt (Hermes session delta).
 * Multiple rows per task; idempotent on (employee, task, idempotency_key).
 */
final class AiEmpUsage
{
    public const OUTCOMES = [
        'completed',
        'error',
        'timeout',
        'cancelled',
        'quota_exhausted',
        'process_exit',
        'unknown',
    ];

    /**
     * @param array<string,mixed> $emp
     * @param array<string,mixed> $usage
     * @return array{ok:bool,id:int,inserted:bool,duplicate:bool}
     */
    public static function report(array $emp, int $taskId, array $usage): array
    {
        $employeeId = (int)$emp['ID'];
        if ($taskId < 1) {
            throw new AiEmpException('task_required', 400);
        }
        if (!Database::tableExists('base_ai_emp_task_usage')) {
            throw new AiEmpException('usage_table_missing', 503);
        }
        $row = AiEmpTasks::find($employeeId, $taskId);
        if ($row === null) {
            throw new AiEmpException('task_not_found', 404);
        }

        $sessionId = AiEmpSupport::str((string)($usage['session_id'] ?? ''), 128);
        $provider = AiEmpSupport::str((string)($usage['provider'] ?? ''), 64);
        $model = AiEmpSupport::str((string)($usage['model'] ?? ''), 128);
        $idem = AiEmpSupport::str((string)($usage['idempotency_key'] ?? ''), 191);
        if ($idem === '') {
            $idem = AiEmpSupport::str(
                ($sessionId !== '' ? $sessionId : ('attempt-' . time()))
                . ':' . ($provider !== '' ? $provider : 'provider')
                . ':' . ($model !== '' ? $model : 'model'),
                191
            );
        }

        $existing = Database::pdo()->prepare(
            'SELECT ID FROM base_ai_emp_task_usage
             WHERE EMPLOYEE_ID = ? AND TASK_ID = ? AND IDEMPOTENCY_KEY = ? LIMIT 1'
        );
        $existing->execute([$employeeId, $taskId, $idem]);
        $prevId = (int)($existing->fetchColumn() ?: 0);
        if ($prevId > 0) {
            // Late deploy / retried usage_report: close a lease still stuck after process exit
            // (incl. outcome=completed without tasks.complete).
            $abandoned = false;
            if (self::shouldAbandonRunningLease($row, $usage)) {
                $ust = Database::pdo()->prepare(
                    'SELECT * FROM base_ai_emp_task_usage WHERE ID = ? LIMIT 1'
                );
                $ust->execute([$prevId]);
                $uro = $ust->fetch(PDO::FETCH_ASSOC);
                if (is_array($uro)) {
                    $payload = self::publicRow($uro);
                    if (!empty($usage['stdout_tail'])) {
                        $payload['stdout_tail'] = (string)$usage['stdout_tail'];
                    }
                    if (array_key_exists('exit_code', $usage)) {
                        $payload['exit_code'] = $usage['exit_code'];
                    }
                    $payload['process_finished'] = true;
                    $abandoned = AiEmpTasks::abandonFromUsage($emp, $taskId, $payload);
                }
            }
            return [
                'ok' => true,
                'id' => $prevId,
                'inserted' => false,
                'duplicate' => true,
                'abandoned' => $abandoned,
            ];
        }

        $outcome = strtolower(AiEmpSupport::str((string)($usage['outcome'] ?? 'unknown'), 32));
        if (!in_array($outcome, self::OUTCOMES, true)) {
            $outcome = 'unknown';
        }
        $attemptIn = (int)($usage['attempt'] ?? 0);
        if ($attemptIn > 0) {
            $attempt = $attemptIn;
        } else {
            $st = Database::pdo()->prepare(
                'SELECT COALESCE(MAX(ATTEMPT), 0) + 1 FROM base_ai_emp_task_usage WHERE EMPLOYEE_ID = ? AND TASK_ID = ?'
            );
            $st->execute([$employeeId, $taskId]);
            $attempt = max(1, (int)$st->fetchColumn());
        }

        $apiCallsError = null;
        if (array_key_exists('api_calls_error', $usage) && $usage['api_calls_error'] !== null && $usage['api_calls_error'] !== '') {
            $apiCallsError = max(0, (int)$usage['api_calls_error']);
        }

        $costUsd = null;
        if (array_key_exists('cost_usd', $usage) && $usage['cost_usd'] !== null && $usage['cost_usd'] !== '') {
            $costUsd = max(0.0, (float)$usage['cost_usd']);
        } elseif (array_key_exists('estimated_cost_usd', $usage) && $usage['estimated_cost_usd'] !== null && $usage['estimated_cost_usd'] !== '') {
            $costUsd = max(0.0, (float)$usage['estimated_cost_usd']);
        }
        $costStatus = AiEmpSupport::str((string)($usage['cost_status'] ?? ''), 32);
        $costSource = AiEmpSupport::str((string)($usage['cost_source'] ?? ''), 64);
        $reqProvider = AiEmpSupport::str((string)($usage['requested_provider'] ?? ''), 64);
        $reqModel = AiEmpSupport::str((string)($usage['requested_model'] ?? ''), 128);
        // QA session META is source of truth for requested_* when edge omitted them.
        $qaInference = [];
        $allowFallback = array_key_exists('allow_fallback', $usage) ? $usage['allow_fallback'] : null;
        if ((string)($row['SOURCE'] ?? '') === AiEmpQa::SOURCE) {
            $qaInference = self::qaInferenceForTask($taskId);
            if ($reqProvider === '' && isset($qaInference['provider'])) {
                $reqProvider = AiEmpSupport::str((string)$qaInference['provider'], 64);
            }
            if ($reqModel === '' && isset($qaInference['model'])) {
                $reqModel = AiEmpSupport::str((string)$qaInference['model'], 128);
            }
            if ($allowFallback === null && array_key_exists('allow_fallback', $qaInference)) {
                $allowFallback = $qaInference['allow_fallback'];
            }
        }
        $mismatch = self::detectModelMismatch($reqProvider, $reqModel, $provider, $model, $allowFallback);
        if ($mismatch !== null) {
            $outcome = 'error';
            if (AiEmpSupport::str((string)($usage['error_class'] ?? ''), 64) === '') {
                $usage['error_class'] = 'model_mismatch';
            }
            if (AiEmpSupport::str((string)($usage['error_summary'] ?? ''), 255) === '') {
                $usage['error_summary'] = $mismatch;
            }
        }

        $hasCostCols = Database::columnExists('base_ai_emp_task_usage', 'COST_USD');
        $now = AiEmpSupport::now();
        if ($hasCostCols) {
            Database::pdo()->prepare(
                'INSERT INTO base_ai_emp_task_usage
                 (EMPLOYEE_ID, TASK_ID, ATTEMPT, SESSION_ID, PROVIDER, MODEL, REQUESTED_PROVIDER, REQUESTED_MODEL,
                  IDEMPOTENCY_KEY, OUTCOME, ERROR_CLASS, ERROR_SUMMARY, API_CALLS, API_CALLS_ERROR,
                  INPUT_TOKENS, OUTPUT_TOKENS, CACHE_READ_TOKENS, CACHE_WRITE_TOKENS, REASONING_TOKENS,
                  COST_USD, COST_STATUS, COST_SOURCE, SOURCE, CREATED_AT)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $employeeId,
                $taskId,
                $attempt,
                $sessionId,
                $provider,
                $model,
                $reqProvider,
                $reqModel,
                $idem,
                $outcome,
                AiEmpSupport::str((string)($usage['error_class'] ?? ''), 64),
                AiEmpSupport::str((string)($usage['error_summary'] ?? ''), 255),
                max(0, (int)($usage['api_calls'] ?? 0)),
                $apiCallsError,
                max(0, (int)($usage['input_tokens'] ?? 0)),
                max(0, (int)($usage['output_tokens'] ?? 0)),
                max(0, (int)($usage['cache_read_tokens'] ?? 0)),
                max(0, (int)($usage['cache_write_tokens'] ?? 0)),
                max(0, (int)($usage['reasoning_tokens'] ?? 0)),
                $costUsd,
                $costStatus,
                $costSource,
                AiEmpSupport::str((string)($row['SOURCE'] ?? ($usage['source'] ?? '')), 32),
                $now,
            ]);
        } else {
            Database::pdo()->prepare(
                'INSERT INTO base_ai_emp_task_usage
                 (EMPLOYEE_ID, TASK_ID, ATTEMPT, SESSION_ID, PROVIDER, MODEL, IDEMPOTENCY_KEY,
                  OUTCOME, ERROR_CLASS, ERROR_SUMMARY, API_CALLS, API_CALLS_ERROR,
                  INPUT_TOKENS, OUTPUT_TOKENS, CACHE_READ_TOKENS, CACHE_WRITE_TOKENS, REASONING_TOKENS,
                  SOURCE, CREATED_AT)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $employeeId,
                $taskId,
                $attempt,
                $sessionId,
                $provider,
                $model,
                $idem,
                $outcome,
                AiEmpSupport::str((string)($usage['error_class'] ?? ''), 64),
                AiEmpSupport::str((string)($usage['error_summary'] ?? ''), 255),
                max(0, (int)($usage['api_calls'] ?? 0)),
                $apiCallsError,
                max(0, (int)($usage['input_tokens'] ?? 0)),
                max(0, (int)($usage['output_tokens'] ?? 0)),
                max(0, (int)($usage['cache_read_tokens'] ?? 0)),
                max(0, (int)($usage['cache_write_tokens'] ?? 0)),
                max(0, (int)($usage['reasoning_tokens'] ?? 0)),
                AiEmpSupport::str((string)($row['SOURCE'] ?? ($usage['source'] ?? '')), 32),
                $now,
            ]);
        }
        $id = (int)Database::pdo()->lastInsertId();
        if ((string)($row['SOURCE'] ?? '') === AiEmpQa::SOURCE || (string)($usage['source'] ?? '') === AiEmpQa::SOURCE) {
            $reserveHint = isset($usage['reserve_usd']) ? (float)$usage['reserve_usd'] : 0.0;
            // Mismatch: release reserve but do not attribute foreign-model spend to the series budget.
            $settleCost = $mismatch !== null ? 0.0 : $costUsd;
            AiEmpQaBudget::settleFromUsage($taskId, $id, $settleCost, $reserveHint);
            if ($mismatch !== null) {
                AiEmpQa::onModelMismatch($employeeId, $taskId, [
                    'requested_provider' => $reqProvider,
                    'requested_model' => $reqModel,
                    'provider' => $provider,
                    'model' => $model,
                    'summary' => $mismatch,
                ]);
            }
        }
        // Hermes process finished without tasks.complete (max_turns / crash / timeout /
        // or exit=0 with outcome=completed but no MCP complete): close the lease + QA turn.
        $abandoned = false;
        if (self::shouldAbandonRunningLease($row, $usage + ['outcome' => $outcome])) {
            $payload = $usage;
            $payload['outcome'] = $outcome;
            $payload['process_finished'] = true;
            if ($mismatch !== null) {
                $payload['error_class'] = AiEmpSupport::str((string)($usage['error_class'] ?? 'model_mismatch'), 64);
                $payload['error_summary'] = AiEmpSupport::str((string)($usage['error_summary'] ?? $mismatch), 500);
            }
            $abandoned = AiEmpTasks::abandonFromUsage($emp, $taskId, $payload);
        }
        return [
            'ok' => true,
            'id' => $id,
            'inserted' => true,
            'duplicate' => false,
            'model_mismatch' => $mismatch !== null,
            'abandoned' => $abandoned,
        ];
    }

    /**
     * Edge CLI watcher sets process_finished / exit_code after Hermes exits.
     * Mid-flight MCP usage_report must NOT abandon a still-working lease.
     *
     * @param array<string,mixed> $taskRow
     * @param array<string,mixed> $usage
     */
    private static function shouldAbandonRunningLease(array $taskRow, array $usage): bool
    {
        if ((string)($taskRow['EXEC_STATUS'] ?? '') !== 'running') {
            return false;
        }
        if (!empty($usage['process_finished'])) {
            return true;
        }
        // Legacy / repair payloads: explicit exit_code from the CLI watcher.
        if (array_key_exists('exit_code', $usage) && $usage['exit_code'] !== null && $usage['exit_code'] !== '') {
            return true;
        }
        return false;
    }

    /**
     * @return array<string,mixed>
     */
    private static function qaInferenceForTask(int $taskId): array
    {
        $st = Database::pdo()->prepare(
            "SELECT s.META_JSON FROM base_ai_emp_qa_messages m
             INNER JOIN base_ai_emp_qa_sessions s ON s.ID = m.SESSION_ID
             WHERE m.TASK_ID = ? AND m.ROLE = 'client' ORDER BY m.ID DESC LIMIT 1"
        );
        $st->execute([$taskId]);
        $metaJson = (string)($st->fetchColumn() ?: '');
        $meta = AiEmpSupport::decode($metaJson);
        return is_array($meta['inference'] ?? null) ? $meta['inference'] : [];
    }

    /**
     * @param mixed $allowFallback
     */
    private static function detectModelMismatch(
        string $reqProvider,
        string $reqModel,
        string $actProvider,
        string $actModel,
        $allowFallback
    ): ?string {
        $forbid = $allowFallback === false || $allowFallback === 0 || $allowFallback === '0'
            || (is_string($allowFallback) && in_array(strtolower($allowFallback), ['false', 'no'], true));
        if (!$forbid) {
            return null;
        }
        if ($reqProvider === '' && $reqModel === '') {
            return null;
        }
        if ($actProvider === '' && $actModel === '') {
            return null;
        }
        $reasons = [];
        if ($reqProvider !== '' && $actProvider !== '' && !self::idsMatch($reqProvider, $actProvider)) {
            $reasons[] = 'provider:' . $actProvider . '!=' . $reqProvider;
        }
        if ($reqModel !== '' && $actModel !== '' && !self::idsMatch($reqModel, $actModel)) {
            $reasons[] = 'model:' . $actModel . '!=' . $reqModel;
        }
        if ($reasons === []) {
            return null;
        }
        return 'model_mismatch:' . implode(',', $reasons);
    }

    private static function idsMatch(string $requested, string $actual): bool
    {
        $r = strtolower(preg_replace('/\s+/', '', $requested) ?? '');
        $a = strtolower(preg_replace('/\s+/', '', $actual) ?? '');
        if ($r === '' || $a === '') {
            return $r === '';
        }
        if ($r === $a) {
            return true;
        }
        return str_ends_with($a, '/' . $r) || str_ends_with($r, '/' . $a)
            || str_ends_with($a, $r) || str_ends_with($r, $a);
    }

    /**
     * @param list<int> $taskIds
     * @return array<int,list<array<string,mixed>>>
     */
    public static function forTaskIds(int $employeeId, array $taskIds): array
    {
        $taskIds = array_values(array_filter(array_map('intval', $taskIds), static fn (int $id): bool => $id > 0));
        if ($employeeId < 1 || $taskIds === [] || !Database::tableExists('base_ai_emp_task_usage')) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
        $st = Database::pdo()->prepare(
            "SELECT * FROM base_ai_emp_task_usage WHERE EMPLOYEE_ID = ? AND TASK_ID IN ($placeholders) ORDER BY ID ASC"
        );
        $st->execute(array_merge([$employeeId], $taskIds));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $tid = (int)$row['TASK_ID'];
            if (!isset($out[$tid])) {
                $out[$tid] = [];
            }
            $out[$tid][] = self::publicRow($row);
        }
        return $out;
    }

    /**
     * @return array{
     *   windows: array<string,array<string,int|null>>,
     *   recent: list<array<string,mixed>>,
     *   by_task: list<array<string,mixed>>
     * }
     */
    public static function summaryForEmployee(int $employeeId, int $recentLimit = 40): array
    {
        if ($employeeId < 1 || !Database::tableExists('base_ai_emp_task_usage')) {
            return [
                'windows' => [
                    '24h' => self::emptyWindow(),
                    '7d' => self::emptyWindow(),
                ],
                'recent' => [],
                'by_task' => [],
            ];
        }
        $now = AiEmpSupport::now();
        return [
            'windows' => [
                '24h' => self::aggregateSince($employeeId, $now - 86400),
                '7d' => self::aggregateSince($employeeId, $now - 7 * 86400),
            ],
            'recent' => self::listRecent($employeeId, $recentLimit),
            'by_task' => self::listByTask($employeeId, 25),
        ];
    }

    /** @return array<string,int|null> */
    private static function emptyWindow(): array
    {
        return [
            'attempts' => 0,
            'tasks' => 0,
            'failed_attempts' => 0,
            'api_calls' => 0,
            'api_calls_error' => null,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cache_read_tokens' => 0,
            'cache_write_tokens' => 0,
            'reasoning_tokens' => 0,
        ];
    }

    /** @return array<string,int|null> */
    private static function aggregateSince(int $employeeId, int $since): array
    {
        $st = Database::pdo()->prepare(
            "SELECT
                COUNT(*) AS attempts,
                COUNT(DISTINCT TASK_ID) AS tasks,
                SUM(CASE WHEN OUTCOME <> 'completed' THEN 1 ELSE 0 END) AS failed_attempts,
                COALESCE(SUM(API_CALLS), 0) AS api_calls,
                SUM(API_CALLS_ERROR) AS api_calls_error_sum,
                SUM(CASE WHEN API_CALLS_ERROR IS NULL THEN 1 ELSE 0 END) AS api_calls_error_nulls,
                COALESCE(SUM(INPUT_TOKENS), 0) AS input_tokens,
                COALESCE(SUM(OUTPUT_TOKENS), 0) AS output_tokens,
                COALESCE(SUM(CACHE_READ_TOKENS), 0) AS cache_read_tokens,
                COALESCE(SUM(CACHE_WRITE_TOKENS), 0) AS cache_write_tokens,
                COALESCE(SUM(REASONING_TOKENS), 0) AS reasoning_tokens
             FROM base_ai_emp_task_usage
             WHERE EMPLOYEE_ID = ? AND CREATED_AT >= ?"
        );
        $st->execute([$employeeId, $since]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $errNulls = (int)($r['api_calls_error_nulls'] ?? 0);
        $errSum = $r['api_calls_error_sum'];
        return [
            'attempts' => (int)($r['attempts'] ?? 0),
            'tasks' => (int)($r['tasks'] ?? 0),
            'failed_attempts' => (int)($r['failed_attempts'] ?? 0),
            'api_calls' => (int)($r['api_calls'] ?? 0),
            'api_calls_error' => $errNulls > 0 && $errSum === null ? null : (int)($errSum ?? 0),
            'input_tokens' => (int)($r['input_tokens'] ?? 0),
            'output_tokens' => (int)($r['output_tokens'] ?? 0),
            'cache_read_tokens' => (int)($r['cache_read_tokens'] ?? 0),
            'cache_write_tokens' => (int)($r['cache_write_tokens'] ?? 0),
            'reasoning_tokens' => (int)($r['reasoning_tokens'] ?? 0),
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function listRecent(int $employeeId, int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_ai_emp_task_usage WHERE EMPLOYEE_ID = ? ORDER BY ID DESC LIMIT ' . $limit
        );
        $st->execute([$employeeId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[] = self::publicRow($row);
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private static function listByTask(int $employeeId, int $taskLimit): array
    {
        $taskLimit = max(1, min(50, $taskLimit));
        $st = Database::pdo()->prepare(
            "SELECT TASK_ID,
                    COUNT(*) AS attempts,
                    COALESCE(SUM(API_CALLS), 0) AS api_calls,
                    SUM(API_CALLS_ERROR) AS api_calls_error_sum,
                    SUM(CASE WHEN API_CALLS_ERROR IS NULL THEN 1 ELSE 0 END) AS api_calls_error_nulls,
                    COALESCE(SUM(INPUT_TOKENS), 0) AS input_tokens,
                    COALESCE(SUM(OUTPUT_TOKENS), 0) AS output_tokens,
                    COALESCE(SUM(CACHE_READ_TOKENS), 0) AS cache_read_tokens,
                    COALESCE(SUM(REASONING_TOKENS), 0) AS reasoning_tokens,
                    SUM(CASE WHEN OUTCOME <> 'completed' THEN 1 ELSE 0 END) AS failed_attempts,
                    MAX(CREATED_AT) AS last_at
             FROM base_ai_emp_task_usage
             WHERE EMPLOYEE_ID = ?
             GROUP BY TASK_ID
             ORDER BY last_at DESC
             LIMIT " . $taskLimit
        );
        $st->execute([$employeeId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $errNulls = (int)($row['api_calls_error_nulls'] ?? 0);
            $errSum = $row['api_calls_error_sum'];
            $out[] = [
                'task_id' => (int)$row['TASK_ID'],
                'attempts' => (int)$row['attempts'],
                'failed_attempts' => (int)$row['failed_attempts'],
                'api_calls' => (int)$row['api_calls'],
                'api_calls_error' => $errNulls > 0 && $errSum === null ? null : (int)($errSum ?? 0),
                'input_tokens' => (int)$row['input_tokens'],
                'output_tokens' => (int)$row['output_tokens'],
                'cache_read_tokens' => (int)$row['cache_read_tokens'],
                'reasoning_tokens' => (int)$row['reasoning_tokens'],
                'last_at' => (int)$row['last_at'],
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function publicRow(array $row): array
    {
        $cost = null;
        if (array_key_exists('COST_USD', $row) && $row['COST_USD'] !== null && $row['COST_USD'] !== '') {
            $cost = (float)$row['COST_USD'];
        }
        return [
            'id' => (int)$row['ID'],
            'task_id' => (int)$row['TASK_ID'],
            'attempt' => (int)$row['ATTEMPT'],
            'session_id' => (string)$row['SESSION_ID'],
            'provider' => (string)$row['PROVIDER'],
            'model' => (string)$row['MODEL'],
            'requested_provider' => (string)($row['REQUESTED_PROVIDER'] ?? ''),
            'requested_model' => (string)($row['REQUESTED_MODEL'] ?? ''),
            'idempotency_key' => (string)$row['IDEMPOTENCY_KEY'],
            'outcome' => (string)$row['OUTCOME'],
            'error_class' => (string)$row['ERROR_CLASS'],
            'error_summary' => (string)$row['ERROR_SUMMARY'],
            'api_calls' => (int)$row['API_CALLS'],
            'api_calls_error' => $row['API_CALLS_ERROR'] === null ? null : (int)$row['API_CALLS_ERROR'],
            'input_tokens' => (int)$row['INPUT_TOKENS'],
            'output_tokens' => (int)$row['OUTPUT_TOKENS'],
            'cache_read_tokens' => (int)$row['CACHE_READ_TOKENS'],
            'cache_write_tokens' => (int)$row['CACHE_WRITE_TOKENS'],
            'reasoning_tokens' => (int)$row['REASONING_TOKENS'],
            'cost_usd' => $cost,
            'cost_status' => (string)($row['COST_STATUS'] ?? ''),
            'cost_source' => (string)($row['COST_SOURCE'] ?? ''),
            'source' => (string)$row['SOURCE'],
            'created_at' => (int)$row['CREATED_AT'],
        ];
    }
}
