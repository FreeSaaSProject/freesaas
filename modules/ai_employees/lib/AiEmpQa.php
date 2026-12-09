<?php
declare(strict_types=1);

/**
 * Manager QA sandbox: synthetic multi-turn client dialogs without real messengers.
 * Isolation is enforced via {@see AiEmpQaContext} + SOURCE_QA tasks.
 */
final class AiEmpQa
{
    public const SOURCE = 'qa_sandbox';

    /**
     * @param array<string,mixed> $opts title, series_id, budget_usd, inference fields…
     * @return array{session_id:int,client_id:int,series_id:int,inference:array<string,mixed>}
     */
    public static function create(int $employeeId, int $managerUserId, string $title = '', array $opts = []): array
    {
        AiEmpOps::requireManage();
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        $seriesId = (int)($opts['series_id'] ?? 0);
        $clientId = 0;
        if ($seriesId > 0) {
            $series = AiEmpQaSeries::find($seriesId);
            if ($series === null || (int)$series['EMPLOYEE_ID'] !== $employeeId) {
                throw new AiEmpException('qa_series_not_found', 404);
            }
            if ((string)$series['STATUS'] !== 'open') {
                throw new AiEmpException('qa_series_closed', 409);
            }
            $clientId = (int)$series['CLIENT_ID'];
        }
        if ($clientId < 1) {
            $clientId = self::ensureSyntheticClient($employeeId, $managerUserId);
        }
        $inference = AiEmpInference::fromInput($opts);
        $sessionBudget = isset($opts['budget_usd']) ? max(0.0, (float)$opts['budget_usd']) : 0.0;
        $now = AiEmpSupport::now();
        $title = AiEmpSupport::str(
            $title !== '' ? $title : (string)($opts['title'] ?? ('QA ' . gmdate('Y-m-d H:i', $now))),
            255
        );
        $meta = [
            'qa' => true,
            'inference' => $inference,
            'budget_usd' => $sessionBudget,
            'spent_usd' => 0.0,
            'reserved_usd' => 0.0,
        ];
        $hasSeriesCol = Database::columnExists('base_ai_emp_qa_sessions', 'SERIES_ID');
        if ($hasSeriesCol) {
            Database::pdo()->prepare(
                'INSERT INTO base_ai_emp_qa_sessions
                 (EMPLOYEE_ID, SERIES_ID, MANAGER_USER_ID, CLIENT_ID, STATUS, TITLE, STARTED_AT, FINISHED_AT, META_JSON)
                 VALUES (?,?,?,?,?,?,?,0,?)'
            )->execute([
                $employeeId,
                $seriesId,
                $managerUserId,
                $clientId,
                'open',
                $title,
                $now,
                AiEmpSupport::json($meta),
            ]);
        } else {
            Database::pdo()->prepare(
                'INSERT INTO base_ai_emp_qa_sessions
                 (EMPLOYEE_ID, MANAGER_USER_ID, CLIENT_ID, STATUS, TITLE, STARTED_AT, FINISHED_AT, META_JSON)
                 VALUES (?,?,?,?,?,?,0,?)'
            )->execute([
                $employeeId,
                $managerUserId,
                $clientId,
                'open',
                $title,
                $now,
                AiEmpSupport::json($meta),
            ]);
        }
        return [
            'session_id' => (int)Database::pdo()->lastInsertId(),
            'client_id' => $clientId,
            'series_id' => $seriesId,
            'inference' => $inference,
        ];
    }

    /**
     * @return array{message_id:int,task_id:int}
     */
    public static function send(int $sessionId, string $text, int $managerUserId): array
    {
        AiEmpOps::requireManage();
        $session = self::getSession($sessionId);
        if ($session === null) {
            throw new AiEmpException('qa_session_not_found', 404);
        }
        if ((string)$session['STATUS'] !== 'open') {
            throw new AiEmpException('qa_session_closed', 409);
        }
        $text = AiEmpSupport::str($text, 4000);
        if ($text === '') {
            throw new AiEmpException('qa_message_required', 400);
        }
        AiEmpSecretGuard::assertClean([$text]);
        $emp = AiEmpEmployees::find((int)$session['EMPLOYEE_ID']);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }

        $budget = AiEmpQaBudget::reserveForSend($session);
        // Re-read META after reserve (budget mutates META_JSON) so inference is never stale/empty.
        $fresh = self::getSession($sessionId);
        $meta = AiEmpSupport::decode((string)(($fresh ?? $session)['META_JSON'] ?? ''));
        $inference = is_array($meta['inference'] ?? null) ? $meta['inference'] : [];

        AiEmpQaContext::enter((int)$session['ID'], (int)$session['EMPLOYEE_ID'], (int)$session['CLIENT_ID']);
        try {
            $now = AiEmpSupport::now();
            Database::pdo()->prepare(
                'INSERT INTO base_ai_emp_qa_messages (SESSION_ID, ROLE, BODY_MD, TASK_ID, LATENCY_MS, CREATED_AT)
                 VALUES (?,?,?,?,0,?)'
            )->execute([(int)$session['ID'], 'client', $text, 0, $now]);
            $msgId = (int)Database::pdo()->lastInsertId();

            $task = AiEmpTasks::create($emp, [
                'title' => 'QA client: ' . mb_substr($text, 0, 80, 'UTF-8'),
                'body_md' => "QA sandbox session #" . (int)$session['ID'] . " (synthetic client).\n"
                    . "Do not treat this as a real messenger. Answer the client briefly.\n"
                    . "Side effects are dry-run: booking/mail/CRM/bot/memory return dry_run=true — do not promise real delivery.\n"
                    . "Email verify codes are never in tool results (manager pastes them as the client).\n"
                    . "Prefer local skill freesaas-knowledge; knowledge.search only as fallback.\n"
                    . "Finish with tasks.complete(lease_id, result_md). tool_log is optional; "
                    . "the server records MCP dry-runs in TOOL_LOG_JSON.isolation.\n\n"
                    . "<<<CLIENT\n" . $text . "\nCLIENT>>>",
                'priority' => 85,
                'source' => self::SOURCE,
                'reply_user_id' => $managerUserId,
                // Wake only after PROGRESS_MD carries <<<QA_INFERENCE>>> (create() would race).
                'skip_wake' => true,
            ], $managerUserId);
            Database::pdo()->prepare(
                'UPDATE base_ai_emp_qa_messages SET TASK_ID = ? WHERE ID = ?'
            )->execute([(int)$task['task_id'], $msgId]);

            $progress = 'qa_session_id=' . (int)$session['ID'] . "\nsent_at=" . $now
                . "\nqa_series_id=" . (int)$budget['series_id']
                . "\nqa_reserve_usd=" . (string)$budget['reserve_usd'];
            if ($inference !== []) {
                $progress .= "\n<<<QA_INFERENCE\n" . AiEmpSupport::json($inference) . "\nQA_INFERENCE>>>";
            }
            Database::pdo()->prepare(
                'UPDATE base_ai_emp_task_leases SET PROGRESS_MD = ? WHERE ID = ?'
            )->execute([$progress, (int)$task['task_id']]);

            $employeeId = (int)$emp['ID'];
            $out = [
                'message_id' => $msgId,
                'task_id' => (int)$task['task_id'],
                'reserve_usd' => $budget['reserve_usd'],
            ];
        } finally {
            AiEmpQaContext::leave();
        }
        AiEmpWake::kick($employeeId);
        return $out;
    }

    /**
     * Called from tasks.complete when SOURCE=qa_sandbox.
     *
     * @param array<string,mixed>|string|null $toolLog runtime-reported tool usage (optional)
     * @return array{session_id:int,latency_ms:int}
     */
    public static function onTaskComplete(
        int $employeeId,
        int $taskId,
        string $resultMd,
        string $progressMd,
        $toolLog = null
    ): array {
        $sessionId = 0;
        if (preg_match('/qa_session_id=(\d+)/', $progressMd, $m)) {
            $sessionId = (int)$m[1];
        }
        $clientCreatedAt = 0;
        $st = Database::pdo()->prepare(
            "SELECT SESSION_ID, CREATED_AT FROM base_ai_emp_qa_messages
             WHERE TASK_ID = ? AND ROLE = 'client' ORDER BY ID DESC LIMIT 1"
        );
        $st->execute([$taskId]);
        $clientRow = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($clientRow)) {
            if ($sessionId < 1) {
                $sessionId = (int)($clientRow['SESSION_ID'] ?? 0);
            }
            $clientCreatedAt = (int)($clientRow['CREATED_AT'] ?? 0);
        }
        if ($sessionId < 1) {
            return ['session_id' => 0, 'latency_ms' => 0];
        }

        // Prefer client message timestamp: checkpoints often overwrite PROGRESS_MD and drop sent_at.
        $sentAt = $clientCreatedAt;
        if ($sentAt < 1 && preg_match('/sent_at=(\d+)/', $progressMd, $m)) {
            $sentAt = (int)$m[1];
        }
        $now = AiEmpSupport::now();
        $latency = $sentAt > 0 ? max(0, $now - $sentAt) * 1000 : 0;

        $log = self::buildToolLog($sessionId, $progressMd, $toolLog, $latency);
        Database::pdo()->prepare(
            'INSERT INTO base_ai_emp_qa_messages
             (SESSION_ID, ROLE, BODY_MD, TASK_ID, LATENCY_MS, TOOL_LOG_JSON, CREATED_AT)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([
            $sessionId,
            'employee',
            AiEmpSupport::str($resultMd, 0),
            $taskId,
            $latency,
            $log !== [] ? AiEmpSupport::json($log) : null,
            $now,
        ]);
        // If edge usage_report never landed (e.g. CSRF), still release the QA budget reserve.
        if (class_exists(AiEmpQaBudget::class, false)) {
            $hasUsage = false;
            if (Database::tableExists('base_ai_emp_task_usage')) {
                $chk = Database::pdo()->prepare(
                    'SELECT 1 FROM base_ai_emp_task_usage WHERE TASK_ID = ? LIMIT 1'
                );
                $chk->execute([$taskId]);
                $hasUsage = (bool)$chk->fetchColumn();
            }
            if (!$hasUsage) {
                $reserveHint = 0.0;
                if (preg_match('/qa_reserve_usd=([0-9.]+)/', $progressMd, $rm)) {
                    $reserveHint = (float)$rm[1];
                }
                AiEmpQaBudget::releaseReserveForTask($taskId, $reserveHint);
            }
        }
        return ['session_id' => $sessionId, 'latency_ms' => $latency];
    }

    /**
     * Usage ingest detected actual provider/model ≠ requested with allow_fallback=false.
     * Annotate the employee QA turn and journal; answer may already be stored (edge reports after complete).
     *
     * @param array{requested_provider?:string,requested_model?:string,provider?:string,model?:string,summary?:string} $info
     */
    public static function onModelMismatch(int $employeeId, int $taskId, array $info): void
    {
        $summary = AiEmpSupport::str((string)($info['summary'] ?? 'model_mismatch'), 255);
        $req = trim((string)($info['requested_provider'] ?? '') . '/' . (string)($info['requested_model'] ?? ''), '/');
        $act = trim((string)($info['provider'] ?? '') . '/' . (string)($info['model'] ?? ''), '/');
        AiEmpJournal::add(
            $employeeId,
            'error',
            'QA model mismatch (fallback forbidden)',
            'Task #' . $taskId . ': requested ' . $req . ', actual ' . $act . '. ' . $summary,
            '',
            0,
            0
        );
        $st = Database::pdo()->prepare(
            "SELECT ID, TOOL_LOG_JSON, BODY_MD FROM base_ai_emp_qa_messages
             WHERE TASK_ID = ? AND ROLE = 'employee' ORDER BY ID DESC LIMIT 1"
        );
        $st->execute([$taskId]);
        $msg = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($msg)) {
            return;
        }
        $log = AiEmpSupport::decode((string)($msg['TOOL_LOG_JSON'] ?? ''));
        if (!is_array($log)) {
            $log = [];
        }
        $log['model_mismatch'] = [
            'requested_provider' => (string)($info['requested_provider'] ?? ''),
            'requested_model' => (string)($info['requested_model'] ?? ''),
            'provider' => (string)($info['provider'] ?? ''),
            'model' => (string)($info['model'] ?? ''),
            'summary' => $summary,
        ];
        $body = (string)($msg['BODY_MD'] ?? '');
        $banner = "[MODEL MISMATCH allow_fallback=false] requested `{$req}`, actual `{$act}`. "
            . "This reply must not be scored as the requested model.\n\n";
        if (!str_contains($body, 'MODEL MISMATCH')) {
            $body = $banner . $body;
        }
        Database::pdo()->prepare(
            'UPDATE base_ai_emp_qa_messages SET TOOL_LOG_JSON = ?, BODY_MD = ? WHERE ID = ?'
        )->execute([AiEmpSupport::json($log), AiEmpSupport::str($body, 0), (int)$msg['ID']]);
    }

    /**
     * @param array<string,mixed>|string|null $toolLog
     * @return array<string,mixed>
     */
    private static function buildToolLog(int $sessionId, string $progressMd, $toolLog, int $latencyMs): array
    {
        $runtime = self::normalizeToolLog($toolLog);
        if ($runtime === [] && preg_match('/<<<TOOL_LOG\s*(.*?)\s*TOOL_LOG>>>/s', $progressMd, $m)) {
            $decoded = json_decode(trim($m[1]), true);
            if (is_array($decoded)) {
                $runtime = self::normalizeToolLog($decoded);
            }
        }
        $isolation = class_exists(AiEmpQaContext::class, false)
            ? AiEmpQaContext::isolationMeta($sessionId)
            : [];
        $out = [
            'schema' => 1,
            'latency_ms' => $latencyMs,
            'runtime' => $runtime,
            'isolation' => $isolation,
            // Model-authored tool_log is explanatory; server tool_calls / dry_runs are authoritative.
            'runtime_authoritative' => false,
            'server_authoritative' => true,
        ];
        // Prefer server tool_calls for summary; fall back to model-reported calls.
        $serverCalls = is_array($isolation['tool_calls'] ?? null) ? $isolation['tool_calls'] : [];
        $calls = is_array($runtime['calls'] ?? null) ? $runtime['calls'] : [];
        $names = [];
        foreach ($serverCalls as $c) {
            if (is_array($c) && isset($c['name'])) {
                $names[] = (string)$c['name'];
            }
        }
        if ($names === []) {
            foreach ($calls as $c) {
                if (is_array($c) && isset($c['name'])) {
                    $names[] = (string)$c['name'];
                } elseif (is_string($c)) {
                    $names[] = $c;
                }
            }
        }
        $joined = implode(' ', $names);
        $dryRuns = is_array($isolation['dry_runs'] ?? null) ? $isolation['dry_runs'] : [];
        $out['summary'] = [
            'mcp_calls' => count($names),
            'server_tool_calls' => count($serverCalls),
            'used_local_skill' => (bool)($runtime['used_local_skill'] ?? false)
                || str_contains(strtolower($joined), 'freesaas-knowledge')
                || !empty($runtime['local_skill']),
            'used_knowledge_search' => (bool)preg_match('/knowledge[._-]?search/i', $joined)
                || !empty($runtime['used_knowledge_search']),
            'side_effects_blocked' => is_array($isolation['blocked'] ?? null) ? $isolation['blocked'] : [],
            'dry_runs' => count($dryRuns),
        ];
        return $out;
    }

    /**
     * @param mixed $toolLog
     * @return array<string,mixed>
     */
    private static function normalizeToolLog($toolLog): array
    {
        if (is_string($toolLog) && trim($toolLog) !== '') {
            $decoded = json_decode($toolLog, true);
            if (is_array($decoded)) {
                $toolLog = $decoded;
            } else {
                return ['raw' => AiEmpSupport::str($toolLog, 8000)];
            }
        }
        if (!is_array($toolLog)) {
            return [];
        }
        // Keep a bounded payload.
        $out = [];
        foreach (['calls', 'local_skill', 'used_local_skill', 'used_knowledge_search', 'notes', 'mcp_calls'] as $k) {
            if (array_key_exists($k, $toolLog)) {
                $out[$k] = $toolLog[$k];
            }
        }
        if ($out === [] && $toolLog !== []) {
            $out = $toolLog;
        }
        $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json) && strlen($json) > 60000) {
            return ['truncated' => true, 'preview' => substr($json, 0, 2000)];
        }
        return $out;
    }

    /**
     * @return array{
     *   session:array<string,mixed>,
     *   messages:list<array<string,mixed>>,
     *   isolation:array<string,mixed>,
     *   secrets:array<string,string>,
     *   telemetry:array<string,mixed>
     * }
     */
    public static function get(int $sessionId): array
    {
        AiEmpOps::requireManage();
        $session = self::getSession($sessionId);
        if ($session === null) {
            throw new AiEmpException('qa_session_not_found', 404);
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_ai_emp_qa_messages WHERE SESSION_ID = ? ORDER BY ID ASC'
        );
        $st->execute([$sessionId]);
        $messages = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return [
            'session' => $session,
            'messages' => $messages,
            'isolation' => AiEmpQaContext::isolationMeta($sessionId),
            'secrets' => AiEmpQaContext::peekSecrets($sessionId),
            'telemetry' => self::buildTelemetry($session, $messages),
        ];
    }

    /**
     * @param array<string,mixed> $session
     * @param list<array<string,mixed>> $messages
     * @return array<string,mixed>
     */
    private static function buildTelemetry(array $session, array $messages): array
    {
        $meta = AiEmpSupport::decode((string)($session['META_JSON'] ?? ''));
        $inference = is_array($meta['inference'] ?? null) ? $meta['inference'] : [];
        $seriesBlock = null;
        $seriesId = (int)($session['SERIES_ID'] ?? 0);
        if ($seriesId > 0) {
            $series = AiEmpQaSeries::find($seriesId);
            if ($series !== null) {
                $seriesBlock = [
                    'series_id' => $seriesId,
                    'budget_usd' => (float)$series['BUDGET_USD'],
                    'spent_usd' => (float)$series['SPENT_USD'],
                    'reserved_usd' => (float)$series['RESERVED_USD'],
                    'status' => (string)$series['STATUS'],
                ];
            }
        }
        $taskIds = [];
        foreach ($messages as $m) {
            $tid = (int)($m['TASK_ID'] ?? 0);
            if ($tid > 0) {
                $taskIds[$tid] = true;
            }
        }
        $usageByTask = AiEmpUsage::forTaskIds((int)$session['EMPLOYEE_ID'], array_keys($taskIds));
        $turns = [];
        $totals = [
            'api_calls' => 0,
            'api_calls_error' => 0,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cache_read_tokens' => 0,
            'reasoning_tokens' => 0,
            'cost_usd' => 0.0,
            'llm_calls' => 0,
        ];
        $seenTasks = [];
        foreach ($messages as $m) {
            $role = (string)($m['ROLE'] ?? '');
            $tid = (int)($m['TASK_ID'] ?? 0);
            // Prefer employee turns; also surface usage for client-only turns (runtime exit before reply).
            if ($role === 'employee') {
                // fall through
            } elseif ($role === 'client' && $tid > 0 && !empty($usageByTask[$tid])) {
                $hasEmployee = false;
                foreach ($messages as $m2) {
                    if ((string)($m2['ROLE'] ?? '') === 'employee' && (int)($m2['TASK_ID'] ?? 0) === $tid) {
                        $hasEmployee = true;
                        break;
                    }
                }
                if ($hasEmployee) {
                    continue;
                }
            } else {
                continue;
            }
            if ($tid > 0 && isset($seenTasks[$tid]) && $role !== 'employee') {
                continue;
            }
            if ($tid > 0) {
                $seenTasks[$tid] = true;
            }
            $rows = $usageByTask[$tid] ?? [];
            $toolLog = AiEmpSupport::decode((string)($m['TOOL_LOG_JSON'] ?? ''));
            $agg = [
                'task_id' => $tid,
                'latency_ms' => (int)($m['LATENCY_MS'] ?? 0),
                'provider' => '',
                'model' => '',
                'requested_provider' => (string)($inference['provider'] ?? ''),
                'requested_model' => (string)($inference['model'] ?? ''),
                'reasoning_effort' => (string)($inference['reasoning_effort'] ?? ''),
                'api_calls' => 0,
                'api_calls_error' => null,
                'input_tokens' => 0,
                'output_tokens' => 0,
                'cache_read_tokens' => 0,
                'reasoning_tokens' => 0,
                'cost_usd' => null,
                'cost_status' => '',
                'outcome' => '',
                'error_class' => '',
                'model_mismatch' => false,
                'tool_log' => $toolLog,
                'isolation_slice' => is_array($toolLog['isolation'] ?? null) ? $toolLog['isolation'] : [],
                'attempts' => $rows,
            ];
            if (is_array($toolLog['model_mismatch'] ?? null)) {
                $agg['model_mismatch'] = true;
            }
            $errKnown = false;
            $errSum = 0;
            $costSum = 0.0;
            $hasCost = false;
            foreach ($rows as $u) {
                $agg['provider'] = (string)($u['provider'] ?? $agg['provider']);
                $agg['model'] = (string)($u['model'] ?? $agg['model']);
                if ((string)($u['requested_provider'] ?? '') !== '') {
                    $agg['requested_provider'] = (string)$u['requested_provider'];
                }
                if ((string)($u['requested_model'] ?? '') !== '') {
                    $agg['requested_model'] = (string)$u['requested_model'];
                }
                $agg['api_calls'] += (int)($u['api_calls'] ?? 0);
                if ($u['api_calls_error'] !== null) {
                    $errKnown = true;
                    $errSum += (int)$u['api_calls_error'];
                }
                $agg['input_tokens'] += (int)($u['input_tokens'] ?? 0);
                $agg['output_tokens'] += (int)($u['output_tokens'] ?? 0);
                $agg['cache_read_tokens'] += (int)($u['cache_read_tokens'] ?? 0);
                $agg['reasoning_tokens'] += (int)($u['reasoning_tokens'] ?? 0);
                if ($u['cost_usd'] !== null) {
                    $hasCost = true;
                    $costSum += (float)$u['cost_usd'];
                }
                $agg['outcome'] = (string)($u['outcome'] ?? $agg['outcome']);
                $agg['error_class'] = (string)($u['error_class'] ?? $agg['error_class']);
                $agg['cost_status'] = (string)($u['cost_status'] ?? $agg['cost_status']);
                if ((string)($u['error_class'] ?? '') === 'model_mismatch' || (string)($u['outcome'] ?? '') === 'error') {
                    if ((string)($u['error_class'] ?? '') === 'model_mismatch') {
                        $agg['model_mismatch'] = true;
                    }
                }
            }
            $agg['api_calls_error'] = $errKnown ? $errSum : null;
            $agg['cost_usd'] = $hasCost ? round($costSum, 6) : null;
            $totals['api_calls'] += $agg['api_calls'];
            $totals['api_calls_error'] += $errKnown ? $errSum : 0;
            $totals['input_tokens'] += $agg['input_tokens'];
            $totals['output_tokens'] += $agg['output_tokens'];
            $totals['cache_read_tokens'] += $agg['cache_read_tokens'];
            $totals['reasoning_tokens'] += $agg['reasoning_tokens'];
            $totals['cost_usd'] += $hasCost ? $costSum : 0.0;
            $totals['llm_calls'] += $agg['api_calls'];
            $turns[] = $agg;
        }
        $totals['cost_usd'] = round($totals['cost_usd'], 6);
        return [
            'series' => $seriesBlock,
            'session_budget_usd' => (float)($meta['budget_usd'] ?? 0),
            'session_spent_usd' => (float)($meta['spent_usd'] ?? 0),
            'session_reserved_usd' => (float)($meta['reserved_usd'] ?? 0),
            'inference_requested' => $inference,
            'turns' => $turns,
            'totals' => $totals,
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function listForEmployee(int $employeeId, int $limit = 30): array
    {
        AiEmpOps::requireManage();
        if (!Database::tableExists('base_ai_emp_qa_sessions')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_ai_emp_qa_sessions WHERE EMPLOYEE_ID = ? ORDER BY ID DESC LIMIT '
            . AiEmpSupport::int($limit, 1, 100, 30)
        );
        $st->execute([$employeeId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array{ok:true}
     */
    public static function finish(int $sessionId, int $score, string $notes): array
    {
        AiEmpOps::requireManage();
        $session = self::getSession($sessionId);
        if ($session === null) {
            throw new AiEmpException('qa_session_not_found', 404);
        }
        $score = AiEmpSupport::int($score, 0, 5, 0);
        $notes = AiEmpSupport::str($notes, 0);
        AiEmpSecretGuard::assertClean([$notes]);
        $now = AiEmpSupport::now();
        $pdo = Database::pdo();
        $pdo->prepare(
            "UPDATE base_ai_emp_qa_sessions SET STATUS = 'finished', SCORE = ?, NOTES_MD = ?, FINISHED_AT = ? WHERE ID = ?"
        )->execute([$score, $notes, $now, $sessionId]);

        // Cancel all unfinished tasks belonging to this QA session.
        $empId = (int)($session['EMPLOYEE_ID'] ?? 0);
        $cancelledTasks = 0;
        if (Database::tableExists('base_ai_emp_qa_messages') && Database::tableExists('base_ai_emp_task_leases')) {
            $st = $pdo->prepare('SELECT DISTINCT TASK_ID FROM base_ai_emp_qa_messages WHERE SESSION_ID = ? AND TASK_ID > 0');
            $st->execute([$sessionId]);
            $tids = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $actor = AiEmpOps::actorUserId();
            foreach ($tids as $tid) {
                $tid = (int)$tid;
                if ($tid < 1) {
                    continue;
                }
                try {
                    AiEmpTasks::cancel($empId, $tid, 'QA session #' . $sessionId . ' finished', $actor);
                    $cancelledTasks++;
                } catch (Throwable $e) {
                    // Already done/cancelled or missing — ignore.
                }
            }
        }
        // Mark any unfired deferred QA intents as cancelled so they never fire after finish.
        $deferred = AiEmpQaContext::deferredIntents($sessionId);
        $unfired = [];
        foreach ($deferred as $i => $row) {
            if (empty($row['fired'])) {
                $unfired[] = $i;
            }
        }
        if ($unfired !== []) {
            AiEmpQaContext::markDeferredFired($sessionId, $unfired);
        }
        return ['ok' => true, 'cancelled_tasks' => $cancelledTasks, 'cancelled_deferred' => count($unfired)];
    }

    /**
     * Manager: fire deferred QA intents as a new synthetic client message (full cycle, no calendar wait).
     *
     * @return array{ok:true,fired:int,message_id?:int,task_id?:int}
     */
    public static function fireDeferred(int $sessionId, int $managerUserId, bool $forceAll = true): array
    {
        AiEmpOps::requireManage();
        $session = self::getSession($sessionId);
        if ($session === null) {
            throw new AiEmpException('qa_session_not_found', 404);
        }
        if ((string)$session['STATUS'] !== 'open') {
            throw new AiEmpException('qa_session_closed', 409);
        }
        $pending = [];
        $now = AiEmpSupport::now();
        foreach (AiEmpQaContext::deferredIntents($sessionId) as $i => $row) {
            if (!empty($row['fired'])) {
                continue;
            }
            $due = (int)($row['due_at'] ?? 0);
            if ($forceAll || $due <= $now) {
                $pending[] = $i;
            }
        }
        if ($pending === []) {
            throw new AiEmpException('qa_no_deferred', 404);
        }
        $fired = AiEmpQaContext::markDeferredFired($sessionId, $pending);
        $lines = ['[QA] Simulated due follow-ups (' . count($fired) . '):'];
        foreach ($fired as $row) {
            $due = (int)($row['due_at'] ?? 0);
            $lines[] = '- ' . (string)($row['kind'] ?? 'deferred')
                . ' due ' . ($due > 0 ? gmdate('Y-m-d H:i', $due) . ' UTC' : '?')
                . ': ' . (string)($row['summary'] ?? '');
        }
        $text = implode("\n", $lines);
        $sent = self::send($sessionId, $text, $managerUserId);
        return ['ok' => true, 'fired' => count($fired)] + $sent;
    }

    /** @return array<string,mixed>|null */
    private static function getSession(int $sessionId): ?array
    {
        if ($sessionId < 1 || !Database::tableExists('base_ai_emp_qa_sessions')) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_ai_emp_qa_sessions WHERE ID = ? LIMIT 1');
        $st->execute([$sessionId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private static function ensureSyntheticClient(int $employeeId, int $managerUserId): int
    {
        if (!class_exists(ClientsRepository::class, false) || !Database::tableExists('base_clients')) {
            return 0;
        }
        $phone = '7000' . str_pad((string)$employeeId, 7, '0', STR_PAD_LEFT);
        $phone = substr($phone, 0, 11);
        $existing = ClientsRepository::findByPhoneDigits($phone);
        if (is_array($existing)) {
            return (int)($existing['id'] ?? $existing['ID'] ?? 0);
        }
        try {
            return ClientsRepository::create([
                'name' => 'QA Synthetic #' . $employeeId,
                'tel' => $phone,
                'mail' => '',
                'password' => '',
                'birthday' => '',
                'gender' => 0,
                'enabled' => 1,
                'registered_at' => time(),
                'status_id' => 0,
                'staff_user_id' => 0,
                'surname' => 'QA',
                'pname' => 'Synthetic',
                'patronymic' => '',
                'passport_serie' => '',
                'passport_number' => '',
                'passport_issued_by' => '',
                'passport_issued_at' => '',
                'passport_birthday' => '',
                'address_passport' => '',
                'address_fact' => '',
                'subscribe' => 0,
                'notes' => 'ai_employees_qa_session employee=' . $employeeId,
            ]);
        } catch (Throwable $e) {
            return 0;
        }
    }
}
