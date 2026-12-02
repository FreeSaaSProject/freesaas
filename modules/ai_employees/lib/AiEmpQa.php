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
     * @return array{session_id:int,client_id:int}
     */
    public static function create(int $employeeId, int $managerUserId, string $title = ''): array
    {
        AiEmpOps::requireManage();
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        $clientId = self::ensureSyntheticClient($employeeId, $managerUserId);
        $now = AiEmpSupport::now();
        $title = AiEmpSupport::str($title !== '' ? $title : ('QA ' . gmdate('Y-m-d H:i', $now)), 255);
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
            AiEmpSupport::json(['qa' => true]),
        ]);
        return ['session_id' => (int)Database::pdo()->lastInsertId(), 'client_id' => $clientId];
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
                    . "When calling tasks.complete, include tool_log: "
                    . "{\"used_local_skill\":true|false,\"used_knowledge_search\":true|false,"
                    . "\"calls\":[{\"name\":\"tool_or_skill\"},...]}.\n\n"
                    . "<<<CLIENT\n" . $text . "\nCLIENT>>>",
                'priority' => 85,
                'source' => self::SOURCE,
                'reply_user_id' => $managerUserId,
            ], $managerUserId);
            Database::pdo()->prepare(
                'UPDATE base_ai_emp_qa_messages SET TASK_ID = ? WHERE ID = ?'
            )->execute([(int)$task['task_id'], $msgId]);

            // Persist session id on lease progress header for complete hook.
            Database::pdo()->prepare(
                'UPDATE base_ai_emp_task_leases SET PROGRESS_MD = ? WHERE ID = ?'
            )->execute(['qa_session_id=' . (int)$session['ID'] . "\nsent_at=" . $now, (int)$task['task_id']]);

            // Wake AFTER leave(): kick → task.pushed → manager Max debug must not hit QA BotSend dry-run.
            $employeeId = (int)$emp['ID'];
            $out = ['message_id' => $msgId, 'task_id' => (int)$task['task_id']];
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
        return ['session_id' => $sessionId, 'latency_ms' => $latency];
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
        ];
        // Convenience flags for managers / acceptance.
        $calls = is_array($runtime['calls'] ?? null) ? $runtime['calls'] : [];
        $names = [];
        foreach ($calls as $c) {
            if (is_array($c) && isset($c['name'])) {
                $names[] = (string)$c['name'];
            } elseif (is_string($c)) {
                $names[] = $c;
            }
        }
        $joined = implode(' ', $names);
        $dryRuns = is_array($isolation['dry_runs'] ?? null) ? $isolation['dry_runs'] : [];
        $out['summary'] = [
            'mcp_calls' => count($names),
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
     *   secrets:array<string,string>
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
        return [
            'session' => $session,
            'messages' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'isolation' => AiEmpQaContext::isolationMeta($sessionId),
            'secrets' => AiEmpQaContext::peekSecrets($sessionId),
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
        Database::pdo()->prepare(
            "UPDATE base_ai_emp_qa_sessions SET STATUS = 'finished', SCORE = ?, NOTES_MD = ?, FINISHED_AT = ? WHERE ID = ?"
        )->execute([$score, $notes, AiEmpSupport::now(), $sessionId]);
        return ['ok' => true];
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
