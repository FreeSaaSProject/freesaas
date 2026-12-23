<?php
declare(strict_types=1);

/**
 * Tasks of digital employees: a task is a base_news ticket (TYPE=2) with machine attributes in
 * base_ai_emp_task_leases. Runtimes take tasks by lease (claim), must renew it while working,
 * checkpoint progress, and complete or release it. An expired lease is reclaimed; if the runtime
 * died during an external operation, the task is NOT retried automatically (uncertain_external_op).
 */
final class AiEmpTasks
{
    public const OPEN_STATUSES = ['pending', 'running', 'deferred', 'waiting_event', 'waiting_approval'];
    public const LEASE_TTL = 900;

    /**
     * Manager assigns a task to an employee (creates the ticket and the lease row).
     *
     * @param array<string,mixed> $emp
     * @return array{task_id:int,news_id:int}
     */
    public static function create(array $emp, array $data, int $actorUserId): array
    {
        $name = AiEmpSupport::str($data['title'] ?? '', 255);
        if ($name === '') {
            throw new AiEmpException('title_required', 400);
        }
        $body = AiEmpSupport::str($data['body_md'] ?? '', 0);
        AiEmpSecretGuard::assertClean([$name, $body]);
        $parentPid = AiEmpSupport::int($data['parent_news_id'] ?? 0, 0, PHP_INT_MAX, 0);
        if ($parentPid < 1) {
            $parentPid = NewsRepository::ensureSystemArchiveFolder('ai_employees');
        }
        $newsId = NewsRepository::create([
            'TYPE' => 2,
            'NAME' => $name,
            'BIG' => $body,
            'USERS_RESP' => '#' . (int)$emp['USER_ID'] . '#',
            'DT_DEADLINE' => AiEmpSupport::int($data['due_at'] ?? 0, 0, PHP_INT_MAX, 0),
            'PID' => $parentPid,
        ], $actorUserId);
        $now = AiEmpSupport::now();
        $pdo = Database::pdo();
        $cols = 'EMPLOYEE_ID, NEWS_ID, PARENT_NEWS_ID, GOAL_ID, EXEC_STATUS, PRIORITY, DEFER_UNTIL, CREATED_AT, UPDATED_AT';
        $marks = '?,?,?,?,?,?,0,?,?';
        $params = [
            (int)$emp['ID'],
            $newsId,
            AiEmpSupport::int($data['parent_news_id'] ?? 0, 0, PHP_INT_MAX, 0),
            AiEmpSupport::int($data['goal_id'] ?? 0, 0, PHP_INT_MAX, 0),
            'pending',
            AiEmpSupport::int($data['priority'] ?? 50, 1, 100, 50),
            $now,
            $now,
        ];
        $source = preg_replace('/[^a-z_]/', '', strtolower(AiEmpSupport::str($data['source'] ?? '', 16))) ?? '';
        if ($source !== '' && self::hasChatCols()) {
            $cols .= ', SOURCE, REPLY_USER_ID';
            $marks .= ',?,?';
            $params[] = $source;
            $params[] = AiEmpSupport::int($data['reply_user_id'] ?? 0, 0, PHP_INT_MAX, 0);
        }
        $pdo->prepare("INSERT INTO base_ai_emp_task_leases ($cols) VALUES ($marks)")->execute($params);
        $taskId = (int)$pdo->lastInsertId();
        AiEmpJournal::add((int)$emp['ID'], 'state_note', 'Task assigned', $name, '', $newsId, $actorUserId);
        // QA send sets PROGRESS_MD (<<<QA_INFERENCE>>>) before wake — early kick would push empty overrides.
        if (empty($data['skip_wake'])) {
            AiEmpWake::kick((int)$emp['ID']);
        }
        return ['task_id' => $taskId, 'news_id' => $newsId];
    }

    private static function hasChatCols(): bool
    {
        static $has = null;
        if ($has === null) {
            $has = Database::columnExists('base_ai_emp_task_leases', 'SOURCE');
        }
        return $has;
    }

    public const SOURCE_MANAGER_CHAT = 'manager_chat';
    /** Open manager messages an employee may hold at once (flood guard). */
    public const CHAT_OPEN_MAX = 10;
    public const CHAT_TEXT_MAX = 2000;

    /**
     * A manager writes to the employee from a messenger. It is a high-priority task the runtime picks
     * up with tasks.claim; the text it passes to tasks.complete (result_md) goes back to this manager's
     * chat (event ai_employees.chat.reply). The brief spells out who is asking and how to answer.
     *
     * @param array<string,mixed> $emp
     * @return array{task_id:int,news_id:int}
     */
    public static function createChat(array $emp, int $managerUserId, string $text): array
    {
        $text = trim(AiEmpSupport::str($text, self::CHAT_TEXT_MAX));
        if ($text === '') {
            throw new AiEmpException('message_required', 400);
        }
        if ($managerUserId < 1) {
            throw new AiEmpException('manager_required', 400);
        }
        AiEmpSecretGuard::assertClean([$text]);
        $employeeId = (int)$emp['ID'];
        if (!Database::tableExists('base_ai_emp_task_leases') || !Database::columnExists('base_ai_emp_task_leases', 'SOURCE')) {
            throw new AiEmpException('migration_pending', 503);
        }
        $st = Database::pdo()->prepare(
            "SELECT COUNT(*) FROM base_ai_emp_task_leases
             WHERE EMPLOYEE_ID = ? AND SOURCE = ? AND EXEC_STATUS IN ('pending','running','deferred','waiting_event','waiting_approval')"
        );
        $st->execute([$employeeId, self::SOURCE_MANAGER_CHAT]);
        if ((int)$st->fetchColumn() >= self::CHAT_OPEN_MAX) {
            throw new AiEmpException('chat_queue_full', 429);
        }
        $st = Database::pdo()->prepare('SELECT name FROM base_users WHERE id = ? LIMIT 1');
        $st->execute([$managerUserId]);
        $name = trim((string)$st->fetchColumn());
        $excerpt = mb_substr(preg_replace('/\s+/u', ' ', $text) ?? $text, 0, 70, 'UTF-8');
        $body = "Message from your manager" . ($name !== '' ? ' ' . $name : '') . " (messenger chat).\n"
            . "Answer him directly and briefly, in the language he wrote in. The text you pass as result_md to tasks.complete\n"
            . "is delivered to his chat verbatim. Use your tools (CRM deals, clients, calendar…) to look facts up instead of guessing.\n"
            . "If you need his decision or missing data, call tasks.ask.\n\n---\n" . $text;
        $res = self::create($emp, [
            'title' => 'Manager message: ' . $excerpt,
            'body_md' => $body,
            'priority' => 90,
            'source' => self::SOURCE_MANAGER_CHAT,
            'reply_user_id' => $managerUserId,
        ], $managerUserId);
        return $res;
    }

    public const SOURCE_EVENT = 'event';

    /**
     * An event worth the employee's attention (a mail reply, a failed lead, a decided approval…): becomes a
     * task with source=event. The body is untrusted outside content — the runtime brief says so.
     *
     * @param array<string,mixed> $emp
     * @return array{task_id:int,news_id:int}
     */
    public static function createEvent(array $emp, string $title, string $bodyMd, int $priority = 60): array
    {
        if (!self::hasChatCols()) {
            throw new AiEmpException('migration_pending', 503);
        }
        return self::create($emp, [
            'title' => AiEmpSupport::str($title, 200),
            'body_md' => $bodyMd,
            'priority' => $priority,
            'source' => self::SOURCE_EVENT,
        ], (int)$emp['USER_ID']);
    }

    /**
     * Lease one specific due task for a push dispatch (the claim logic of claim(), by id). Tasks with an
     * external operation in flight are never leased here — recovery of those is the sweep's job.
     *
     * @param array<string,mixed> $emp
     * @return array<string,mixed>|null the leased task row (LEASE_ID, LEASE_EXPIRES_AT set) or null
     */
    public static function leaseTask(array $emp, int $taskId, string $runtimeLabel, int $ttl): ?array
    {
        $employeeId = (int)$emp['ID'];
        $now = AiEmpSupport::now();
        $leaseId = bin2hex(random_bytes(12));
        $st = Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'running', LEASE_ID = ?, LEASE_RUNTIME = ?,
                    LEASE_EXPIRES_AT = ?, ATTEMPTS = ATTEMPTS + 1, UPDATED_AT = ?
             WHERE ID = ? AND EMPLOYEE_ID = ? AND EXEC_STATUS IN ('pending','deferred') AND DEFER_UNTIL <= ?
               AND EXTERNAL_OP_IN_FLIGHT = 0 AND UNCERTAIN_EXTERNAL_OP = 0"
        );
        $st->execute([$leaseId, AiEmpSupport::str($runtimeLabel, 191), $now + $ttl, $now, $taskId, $employeeId, $now]);
        return $st->rowCount() === 1 ? self::find($employeeId, $taskId) : null;
    }

    /** A dispatch that never reached the runtime: back to the queue, the lease is void and the attempt is not counted. */
    public static function unlease(int $employeeId, int $taskId, string $leaseId): void
    {
        Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'pending', LEASE_ID = '', LEASE_EXPIRES_AT = 0,
                    ATTEMPTS = GREATEST(ATTEMPTS - 1, 0), UPDATED_AT = ?
             WHERE ID = ? AND EMPLOYEE_ID = ? AND LEASE_ID = ? AND EXEC_STATUS = 'running'"
        )->execute([AiEmpSupport::now(), $taskId, $employeeId, $leaseId]);
    }

    /** SELECT fragment for the chat columns; tolerates an instance where migration 004 has not run yet. */
    private static function chatCols(): string
    {
        static $has = null;
        if ($has === null) {
            $has = Database::columnExists('base_ai_emp_task_leases', 'SOURCE');
        }
        return $has ? 't.SOURCE, t.REPLY_USER_ID' : "'' AS SOURCE, 0 AS REPLY_USER_ID";
    }

    /** @return list<array<string,mixed>> */
    public static function openForEmployee(int $employeeId, int $limit = 20): array
    {
        if (!Database::tableExists('base_ai_emp_task_leases')) {
            return [];
        }
        $in = implode(',', array_fill(0, count(self::OPEN_STATUSES), '?'));
        $st = Database::pdo()->prepare(
            "SELECT t.ID, t.NEWS_ID, t.EXEC_STATUS, t.PRIORITY, t.DEFER_UNTIL, t.WAIT_EVENT_NOTE, t.UNCERTAIN_EXTERNAL_OP,
                    " . self::chatCols() . ", t.LEASE_RUNTIME, t.LEASE_EXPIRES_AT, n.NAME AS title, n.DT_DEADLINE AS due_at
             FROM base_ai_emp_task_leases t LEFT JOIN base_news n ON n.ID = t.NEWS_ID
             WHERE t.EMPLOYEE_ID = ? AND t.EXEC_STATUS IN ($in)
             ORDER BY t.PRIORITY DESC, t.ID ASC LIMIT " . AiEmpSupport::int($limit, 1, 100, 20)
        );
        $st->execute(array_merge([$employeeId], self::OPEN_STATUSES));
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string,mixed>|null */
    public static function find(int $employeeId, int $taskId): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT t.*, n.NAME AS title, n.BIG AS body_md FROM base_ai_emp_task_leases t
             LEFT JOIN base_news n ON n.ID = t.NEWS_ID WHERE t.ID = ? AND t.EMPLOYEE_ID = ? LIMIT 1'
        );
        $st->execute([$taskId, $employeeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Manager lookup by lease id (any employee). Includes assignment body and result_md.
     *
     * @return array<string,mixed>|null
     */
    public static function findAny(int $taskId): ?array
    {
        if ($taskId < 1 || !Database::tableExists('base_ai_emp_task_leases')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT t.*, n.NAME AS title, n.BIG AS body_md, n.DT_DEADLINE AS due_at,
                    u.name AS employee_name, e.USER_ID AS employee_user_id
             FROM base_ai_emp_task_leases t
             LEFT JOIN base_news n ON n.ID = t.NEWS_ID
             LEFT JOIN base_ai_employees e ON e.ID = t.EMPLOYEE_ID
             LEFT JOIN base_users u ON u.id = e.USER_ID
             WHERE t.ID = ? LIMIT 1'
        );
        $st->execute([$taskId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Full manager DTO for one task (open or finished).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function managerView(array $row): array
    {
        $now = AiEmpSupport::now();
        $leaseExp = (int)($row['LEASE_EXPIRES_AT'] ?? 0);
        return [
            'task_id' => (int)($row['ID'] ?? 0),
            'employee_id' => (int)($row['EMPLOYEE_ID'] ?? 0),
            'employee_name' => (string)($row['employee_name'] ?? ''),
            'employee_user_id' => (int)($row['employee_user_id'] ?? 0),
            'news_id' => (int)($row['NEWS_ID'] ?? 0),
            'title' => (string)($row['title'] ?? ''),
            'body_md' => (string)($row['body_md'] ?? ''),
            'status' => (string)($row['EXEC_STATUS'] ?? ''),
            'priority' => (int)($row['PRIORITY'] ?? 0),
            'progress_md' => (string)($row['PROGRESS_MD'] ?? ''),
            'result_md' => (string)($row['RESULT_MD'] ?? ''),
            'question' => (string)($row['WAIT_EVENT_NOTE'] ?? ''),
            'source' => (string)($row['SOURCE'] ?? ''),
            'uncertain_external_op' => (int)($row['UNCERTAIN_EXTERNAL_OP'] ?? 0) === 1,
            'attempts' => (int)($row['ATTEMPTS'] ?? 0),
            'lease_runtime' => (string)($row['LEASE_RUNTIME'] ?? ''),
            'lease_expires_at' => $leaseExp,
            'lease_expired' => $leaseExp > 0 && $leaseExp < $now,
            'created_at' => (int)($row['CREATED_AT'] ?? 0),
            'updated_at' => (int)($row['UPDATED_AT'] ?? 0),
            'due_at' => (int)($row['due_at'] ?? 0),
        ];
    }

    /**
     * Manager list row. Includes full result_md (ROP needs the answer without a second call);
     * result_preview stays a short scan aid.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function managerListItem(array $row): array
    {
        $result = (string)($row['RESULT_MD'] ?? '');
        $now = AiEmpSupport::now();
        $leaseExp = (int)($row['LEASE_EXPIRES_AT'] ?? 0);
        return [
            'task_id' => (int)($row['ID'] ?? 0),
            'employee_id' => (int)($row['EMPLOYEE_ID'] ?? 0),
            'employee_name' => (string)($row['employee_name'] ?? ''),
            'news_id' => (int)($row['NEWS_ID'] ?? 0),
            'title' => (string)($row['title'] ?? ''),
            'status' => (string)($row['EXEC_STATUS'] ?? ''),
            'priority' => (int)($row['PRIORITY'] ?? 0),
            'question' => (string)($row['WAIT_EVENT_NOTE'] ?? ''),
            'uncertain_external_op' => (int)($row['UNCERTAIN_EXTERNAL_OP'] ?? 0) === 1,
            'has_result' => $result !== '',
            'result_preview' => AiEmpSupport::str($result, 400),
            'result_md' => $result,
            'lease_runtime' => (string)($row['LEASE_RUNTIME'] ?? ''),
            'lease_expires_at' => $leaseExp,
            'lease_expired' => $leaseExp > 0 && $leaseExp < $now,
            'updated_at' => (int)($row['UPDATED_AT'] ?? 0),
            'created_at' => (int)($row['CREATED_AT'] ?? 0),
        ];
    }

    /**
     * Take the best available task. Expired leases are reclaimed here; an expired lease with an
     * external operation in flight becomes waiting_approval (manual check, never a blind retry).
     *
     * @return array<string,mixed>|null null when nothing is available
     */
    public static function claim(array $emp, string $runtimeLabel, int $ttl = self::LEASE_TTL): ?array
    {
        $employeeId = (int)$emp['ID'];
        $pdo = Database::pdo();
        $now = AiEmpSupport::now();
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                "SELECT ID, EXTERNAL_OP_IN_FLIGHT FROM base_ai_emp_task_leases
                 WHERE EMPLOYEE_ID = ? AND (
                    (EXEC_STATUS IN ('pending','deferred') AND DEFER_UNTIL <= ?)
                    OR (EXEC_STATUS = 'running' AND LEASE_EXPIRES_AT < ?)
                 )
                 ORDER BY PRIORITY DESC, ID ASC LIMIT 1 FOR UPDATE"
            );
            $st->execute([$employeeId, $now, $now]);
            $cand = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($cand)) {
                $pdo->commit();
                return null;
            }
            $taskId = (int)$cand['ID'];
            if ((int)$cand['EXTERNAL_OP_IN_FLIGHT'] === 1) {
                // The previous runtime may have executed an external side effect without recording it.
                $pdo->prepare(
                    "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'waiting_approval', UNCERTAIN_EXTERNAL_OP = 1,
                            LEASE_ID = '', LEASE_EXPIRES_AT = 0, UPDATED_AT = ? WHERE ID = ?"
                )->execute([$now, $taskId]);
                $pdo->commit();
                $uncertainRow = self::find($employeeId, $taskId);
                $uncertainTitle = (string)($uncertainRow['title'] ?? '');
                AiEmpJournal::add($employeeId, 'help_request', 'Uncertain external operation', 'Task #' . $taskId, '', 0, 0);
                EventBus::emit('ai_employees.help_requested', [
                    'employee_id' => $employeeId,
                    'task_id' => $taskId,
                    'reason' => 'uncertain_external_op',
                    'title' => $uncertainTitle,
                    'question' => '',
                ]);
                return self::claim($emp, $runtimeLabel, $ttl);
            }
            $leaseId = bin2hex(random_bytes(12));
            $pdo->prepare(
                "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'running', LEASE_ID = ?, LEASE_RUNTIME = ?,
                        LEASE_EXPIRES_AT = ?, ATTEMPTS = ATTEMPTS + 1, UPDATED_AT = ? WHERE ID = ?"
            )->execute([$leaseId, AiEmpSupport::str($runtimeLabel, 191), $now + $ttl, $now, $taskId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $row = self::find($employeeId, $taskId);
        return $row;
    }

    /** @return array<string,mixed> the row after a successful lease check; throws lease_lost otherwise */
    public static function assertLease(int $employeeId, int $taskId, string $leaseId): array
    {
        $row = self::find($employeeId, $taskId);
        if ($row === null || (string)$row['LEASE_ID'] === '' || !hash_equals((string)$row['LEASE_ID'], $leaseId)) {
            throw new AiEmpException('lease_lost', 409);
        }
        if ((int)$row['LEASE_EXPIRES_AT'] < AiEmpSupport::now()) {
            throw new AiEmpException('lease_expired', 409);
        }
        return $row;
    }

    public static function renew(array $emp, int $taskId, string $leaseId, int $ttl = self::LEASE_TTL): int
    {
        self::assertLease((int)$emp['ID'], $taskId, $leaseId);
        $until = AiEmpSupport::now() + $ttl;
        Database::pdo()->prepare('UPDATE base_ai_emp_task_leases SET LEASE_EXPIRES_AT = ?, UPDATED_AT = ? WHERE ID = ?')
            ->execute([$until, AiEmpSupport::now(), $taskId]);
        return $until;
    }

    /**
     * Checkpoint: save progress; external_op = start|end marks a side effect in flight.
     * An in-flight external op survives a crash as uncertain (see claim).
     */
    public static function checkpoint(array $emp, int $taskId, string $leaseId, string $progressMd, string $externalOp = ''): void
    {
        $employeeId = (int)$emp['ID'];
        $row = self::assertLease($employeeId, $taskId, $leaseId);
        AiEmpSecretGuard::assertClean([$progressMd]);
        $progressMd = self::mergeQaProgressHeader((string)($row['PROGRESS_MD'] ?? ''), $progressMd);
        $sets = ['PROGRESS_MD = ?', 'UPDATED_AT = ?'];
        $params = [AiEmpSupport::str($progressMd, 0), AiEmpSupport::now()];
        if ($externalOp === 'start') {
            $sets[] = 'EXTERNAL_OP_IN_FLIGHT = 1';
        } elseif ($externalOp === 'end') {
            $sets[] = 'EXTERNAL_OP_IN_FLIGHT = 0';
            $sets[] = 'UNCERTAIN_EXTERNAL_OP = 0';
        }
        $params[] = $taskId;
        Database::pdo()->prepare('UPDATE base_ai_emp_task_leases SET ' . implode(', ', $sets) . ' WHERE ID = ?')->execute($params);
    }

    /**
     * Keep QA header lines + <<<QA_INFERENCE>>> when the runtime overwrites progress.
     * Without this, a re-push after checkpoint loses session model overrides.
     */
    private static function mergeQaProgressHeader(string $previous, string $next): string
    {
        $keep = [];
        foreach (['qa_session_id', 'sent_at', 'qa_series_id', 'qa_reserve_usd'] as $key) {
            if (preg_match('/^' . preg_quote($key, '/') . '=.*$/m', $previous, $m)
                && !preg_match('/^' . preg_quote($key, '/') . '=/m', $next)) {
                $keep[] = $m[0];
            }
        }
        $hasInfNext = (bool)preg_match('/<<<QA_INFERENCE\b/', $next);
        if (!$hasInfNext && preg_match('/<<<QA_INFERENCE\s*.*?\s*QA_INFERENCE>>>/s', $previous, $im)) {
            $keep[] = trim($im[0]);
        }
        if ($keep === []) {
            return $next;
        }
        return implode("\n", $keep) . ($next !== '' ? "\n" . $next : '');
    }

    /**
     * @param array<string,mixed>|string|null $toolLog optional runtime tool usage (QA sandbox → TOOL_LOG_JSON)
     */
    public static function complete(array $emp, int $taskId, string $leaseId, string $resultMd, $toolLog = null): void
    {
        $employeeId = (int)$emp['ID'];
        try {
            self::assertLease($employeeId, $taskId, $leaseId);
        } catch (AiEmpException $e) {
            if ($e->codeName === 'lease_lost' && self::completeLate($emp, $taskId, $resultMd)) {
                return;
            }
            throw $e;
        }
        self::markDone($emp, $taskId, $resultMd, $toolLog);
    }

    /** How long after a runtime-exit close a real tasks.complete may still replace the placeholder. */
    public const LATE_COMPLETE_WINDOW = 21600;

    /**
     * The edge watcher closed the task ([RUNTIME EXIT…] placeholder, lease cleared) while the agent was
     * still alive and finished later. The employee's own real answer replaces the placeholder so the
     * result is not lost. Only placeholders written by abandonFromUsage() are replaced; a genuine result
     * is never overwritten. Manager-chat and QA tasks keep the strict lease contract.
     */
    private static function completeLate(array $emp, int $taskId, string $resultMd): bool
    {
        $employeeId = (int)$emp['ID'];
        $row = self::find($employeeId, $taskId);
        if ($row === null || (string)($row['EXEC_STATUS'] ?? '') !== 'done') {
            return false;
        }
        $source = (string)($row['SOURCE'] ?? '');
        if ($source === AiEmpQa::SOURCE || $source === self::SOURCE_MANAGER_CHAT) {
            return false;
        }
        if (strncmp((string)($row['RESULT_MD'] ?? ''), '[RUNTIME EXIT', 13) !== 0) {
            return false;
        }
        if ((int)($row['UPDATED_AT'] ?? 0) < AiEmpSupport::now() - self::LATE_COMPLETE_WINDOW) {
            return false;
        }
        AiEmpSecretGuard::assertClean([$resultMd]);
        $upd = Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET RESULT_MD = ?, UPDATED_AT = ?
             WHERE ID = ? AND EMPLOYEE_ID = ? AND EXEC_STATUS = 'done' AND RESULT_MD LIKE '[RUNTIME EXIT%'"
        );
        $upd->execute([AiEmpSupport::str($resultMd, 0), AiEmpSupport::now(), $taskId, $employeeId]);
        if ($upd->rowCount() < 1) {
            return false;
        }
        $title = trim((string)($row['title'] ?? '')) !== '' ? (string)$row['title'] : ('Task #' . $taskId);
        AiEmpJournal::add(
            $employeeId,
            'report',
            $title,
            AiEmpSupport::str($resultMd, 0) !== '' ? AiEmpSupport::str($resultMd, 0) : 'Task done',
            '',
            (int)($row['NEWS_ID'] ?? 0),
            0
        );
        return true;
    }

    /**
     * Edge posted usage after Hermes exited without tasks.complete (max_turns, crash, timeout…).
     * Closes a still-running lease and delivers QA/manager side-effects as for a normal complete.
     *
     * @param array<string,mixed> $emp
     * @param array<string,mixed> $usage normalized usage row fields + optional stdout_tail
     * @return bool true when a running lease was closed
     */
    public static function abandonFromUsage(array $emp, int $taskId, array $usage): bool
    {
        $employeeId = (int)$emp['ID'];
        $row = self::find($employeeId, $taskId);
        if ($row === null) {
            return false;
        }
        $status = (string)($row['EXEC_STATUS'] ?? '');
        // Already finished by a racing tasks.complete — leave it.
        if (!in_array($status, ['running', 'pending', 'deferred'], true)) {
            return false;
        }
        $outcome = strtolower(AiEmpSupport::str((string)($usage['outcome'] ?? 'process_exit'), 32));
        $errClass = AiEmpSupport::str((string)($usage['error_class'] ?? ''), 64);
        $errSum = AiEmpSupport::str((string)($usage['error_summary'] ?? ''), 500);
        $stdout = AiEmpSupport::str((string)($usage['stdout_tail'] ?? ''), 0);
        if ($stdout === '') {
            $stdout = $errSum;
        }
        $apiCalls = max(0, (int)($usage['api_calls'] ?? 0));
        $maxTools = 0;
        if ((string)($row['SOURCE'] ?? '') === AiEmpQa::SOURCE) {
            $inf = [];
            if (preg_match('/<<<QA_INFERENCE\s*(.*?)\s*QA_INFERENCE>>>/s', (string)($row['PROGRESS_MD'] ?? ''), $im)) {
                $decoded = json_decode(trim($im[1]), true);
                if (is_array($decoded)) {
                    $inf = $decoded;
                }
            }
            $maxTools = (int)($inf['max_tool_iterations'] ?? 0);
        }
        $hitCap = $maxTools > 0 && $apiCalls >= $maxTools;
        $exitCode = array_key_exists('exit_code', $usage) ? (string)$usage['exit_code'] : '';
        if ($outcome === 'completed') {
            $banner = '[RUNTIME EXIT] Hermes finished (outcome=completed'
                . ($exitCode !== '' ? ', exit=' . $exitCode : '')
                . ') but did **not** call tasks.complete — answer salvaged from stdout.\n';
        } else {
            $banner = '[RUNTIME EXIT without tasks.complete] outcome=`' . $outcome . '`'
                . ($errClass !== '' ? ' class=`' . $errClass . '`' : '')
                . ($exitCode !== '' ? ' exit=' . $exitCode : '')
                . ($hitCap ? ' (api_calls=' . $apiCalls . ' ≥ max_tool_iterations=' . $maxTools . ')' : '')
                . ".\n";
        }
        $body = trim($stdout);
        // Drop leading Hermes install noise if a later answer exists.
        if (preg_match('/(?:^|\n)(#{1,3}\s|\*\*[A-Za-zА-Яа-я].{8,}|Your task is complete)/u', $body, $hm, PREG_OFFSET_CAPTURE)) {
            $cut = (int)$hm[0][1];
            if ($cut > 80) {
                $body = ltrim(substr($body, $cut));
            }
        }
        $resultMd = $banner . ($body !== '' ? "\n" . $body : ($errSum !== '' ? "\n" . $errSum : "\n(no stdout)"));
        $toolLog = [
            'runtime_exit' => [
                'outcome' => $outcome,
                'error_class' => $errClass,
                'error_summary' => $errSum,
                'exit_code' => $exitCode !== '' ? (int)$exitCode : null,
                'api_calls' => $apiCalls,
                'max_tool_iterations' => $maxTools,
                'hit_max_turns' => $hitCap,
                'missing_complete' => true,
            ],
        ];
        self::markDone($emp, $taskId, $resultMd, $toolLog);
        AiEmpJournal::add(
            $employeeId,
            'error',
            'Runtime exit without complete',
            'Task #' . $taskId . ': ' . $outcome
                . ($exitCode !== '' ? ' exit=' . $exitCode : '')
                . ($hitCap ? ' (max_tool_iterations)' : '')
                . ($errClass !== '' ? ' / ' . $errClass : ''),
            '',
            (int)($row['NEWS_ID'] ?? 0),
            0
        );
        if (class_exists(AiEmpHierarchy::class, false)) {
            AiEmpHierarchy::notifyManagers($employeeId, 'task_failed', [
                'entity_key' => 'task_fail:' . $taskId,
                'source_kind' => (string)($row['SOURCE_KIND'] ?? ''),
                'title' => 'Task #' . $taskId . ' failed (' . $outcome . ')',
                'body' => mb_substr($resultMd, 0, 800),
                'priority' => 80,
            ]);
        }
        return true;
    }

    /**
     * @param array<string,mixed> $emp
     * @param array<string,mixed>|string|null $toolLog
     */
    private static function markDone(array $emp, int $taskId, string $resultMd, $toolLog = null): void
    {
        $employeeId = (int)$emp['ID'];
        AiEmpSecretGuard::assertClean([$resultMd]);
        $row = self::find($employeeId, $taskId);
        Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'done', RESULT_MD = ?, LEASE_ID = '', LEASE_EXPIRES_AT = 0,
                    EXTERNAL_OP_IN_FLIGHT = 0, UPDATED_AT = ?
             WHERE ID = ? AND EXEC_STATUS NOT IN ('done','cancelled')"
        )->execute([AiEmpSupport::str($resultMd, 0), AiEmpSupport::now(), $taskId]);
        if (class_exists(AiEmpHierarchy::class, false)) {
            $srcKind = (string)($row['SOURCE_KIND'] ?? '');
            AiEmpHierarchy::notifyManagers($employeeId, 'task_completed', [
                'entity_key' => 'task_done:' . $taskId,
                'source_kind' => $srcKind,
                'title' => 'Task #' . $taskId . ' completed: ' . (string)($row['TITLE'] ?? ''),
                'body' => mb_substr($resultMd, 0, 600),
                'priority' => 50,
            ]);
            // Check if subordinate's queue is now empty.
            $stQ = Database::pdo()->prepare(
                "SELECT COUNT(*) FROM base_ai_emp_task_leases
                 WHERE EMPLOYEE_ID = ? AND EXEC_STATUS IN ('pending','running')"
            );
            $stQ->execute([$employeeId]);
            if ((int)$stQ->fetchColumn() === 0) {
                AiEmpHierarchy::notifyManagers($employeeId, 'queue_empty', [
                    'entity_key' => 'queue_empty:' . $employeeId,
                    'source_kind' => $srcKind,
                    'title' => 'Work queue empty',
                    'body' => 'Subordinate #' . $employeeId . ' has no pending or running tasks.',
                    'priority' => 40,
                ]);
            }
        }
        $row = self::find($employeeId, $taskId);
        if ($row === null) {
            return;
        }
        if ((string)($row['SOURCE'] ?? '') === self::SOURCE_MANAGER_CHAT) {
            // A chat answer is delivered to the asking manager (not a work report): state note + reply event.
            AiEmpJournal::add($employeeId, 'state_note', 'Replied to manager', (string)($row['title'] ?? ''), '', (int)($row['NEWS_ID'] ?? 0), 0);
            EventBus::emit('ai_employees.chat.reply', [
                'employee_id' => $employeeId,
                'task_id' => $taskId,
                'manager_user_id' => (int)($row['REPLY_USER_ID'] ?? 0),
                'title' => (string)($row['title'] ?? ''),
                'text' => AiEmpSupport::str($resultMd, 0),
            ]);
            AiEmpWake::kick($employeeId);
            return;
        }
        if ((string)($row['SOURCE'] ?? '') === AiEmpQa::SOURCE) {
            $qaText = AiEmpSupport::str($resultMd, 0);
            if (class_exists(AiEmpQaContext::class, false) && !AiEmpQaContext::active()) {
                AiEmpQaContext::bindFromTaskProgress(
                    $employeeId,
                    $taskId,
                    (string)($row['PROGRESS_MD'] ?? ''),
                    (int)($row['ATTEMPTS'] ?? 0)
                );
            }
            // Idempotent if tasks.complete already wrote the employee turn.
            $exists = Database::pdo()->prepare(
                "SELECT 1 FROM base_ai_emp_qa_messages WHERE TASK_ID = ? AND ROLE = 'employee' LIMIT 1"
            );
            $exists->execute([$taskId]);
            $qaMeta = ['session_id' => 0, 'latency_ms' => 0];
            if (!$exists->fetchColumn()) {
                $qaMeta = AiEmpQa::onTaskComplete(
                    $employeeId,
                    $taskId,
                    $qaText,
                    (string)($row['PROGRESS_MD'] ?? ''),
                    $toolLog
                );
            }
            if (class_exists(AiEmpTokens::class, false)) {
                AiEmpTokens::revokeQaForTask($employeeId, $taskId, 0);
            }
            AiEmpJournal::add($employeeId, 'state_note', 'QA reply', (string)($row['title'] ?? ''), '', (int)($row['NEWS_ID'] ?? 0), 0);
            // Debug/bot trail: task.pushed already fired on wake; managers need a matching "ready" line.
            EventBus::emit('ai_employees.qa.replied', [
                'employee_id' => $employeeId,
                'task_id' => $taskId,
                'session_id' => (int)($qaMeta['session_id'] ?? 0),
                'latency_ms' => (int)($qaMeta['latency_ms'] ?? 0),
                'manager_user_id' => (int)($row['REPLY_USER_ID'] ?? 0),
                'title' => (string)($row['title'] ?? ''),
                'text' => $qaText,
            ]);
            AiEmpWake::kick($employeeId);
            return;
        }
        // Journal summary = full result so managers see the answer without a separate task get;
        // title keeps the assignment name for scanning the feed.
        $doneTitle = trim((string)($row['title'] ?? '')) !== ''
            ? (string)$row['title']
            : ('Task #' . $taskId);
        AiEmpJournal::add(
            $employeeId,
            'report',
            $doneTitle,
            AiEmpSupport::str($resultMd, 0) !== '' ? AiEmpSupport::str($resultMd, 0) : 'Task done',
            '',
            (int)($row['NEWS_ID'] ?? 0),
            0
        );
        AiEmpWake::kick($employeeId);
    }

    /** Give the task back to the queue (no progress is lost; PROGRESS_MD stays). */
    public static function release(array $emp, int $taskId, string $leaseId, string $reason, int $deferUntil = 0): void
    {
        $employeeId = (int)$emp['ID'];
        $row = self::assertLease($employeeId, $taskId, $leaseId);
        if ((int)$row['EXTERNAL_OP_IN_FLIGHT'] === 1) {
            throw new AiEmpException('external_op_in_flight', 409);
        }
        $deferUntil = max(0, $deferUntil);
        // QA: never park a deferred follow-up in the real wake queue — record intent on the session.
        if (
            $deferUntil > 0
            && (string)($row['SOURCE'] ?? '') === AiEmpQa::SOURCE
            && class_exists(AiEmpQaContext::class, false)
        ) {
            if (!AiEmpQaContext::active()) {
                AiEmpQaContext::bindFromTaskProgress(
                    $employeeId,
                    $taskId,
                    (string)($row['PROGRESS_MD'] ?? ''),
                    (int)($row['ATTEMPTS'] ?? 0)
                );
            }
            $payload = [
                'ok' => true,
                'dry_run' => true,
                'qa' => true,
                'task_id' => $taskId,
                'defer_until' => $deferUntil,
                'message' => 'qa_defer_simulated',
            ];
            AiEmpQaContext::noteBlocked('task_defer');
            $deferredId = AiEmpQaContext::noteDeferred([
                'kind' => 'task_defer',
                'due_at' => $deferUntil,
                'summary' => AiEmpSupport::str($reason !== '' ? $reason : ('Deferred task #' . $taskId), 500),
                'payload' => ['task_id' => $taskId],
                'idempotency_key' => 'task_defer:' . $taskId . ':' . $deferUntil,
            ]);
            $payload['deferred_id'] = $deferredId;
            AiEmpQaContext::noteDryRun('task_defer', $payload, [
                'task_id' => $taskId,
                'defer_until' => $deferUntil,
                'reason' => AiEmpSupport::str($reason, 200),
            ]);
            Database::pdo()->prepare(
                "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'cancelled', DEFER_UNTIL = 0, LEASE_ID = '',
                        LEASE_EXPIRES_AT = 0, RESULT_MD = ?, UPDATED_AT = ? WHERE ID = ?"
            )->execute([
                AiEmpSupport::str('QA deferred (simulated, not queued): ' . $reason, 0),
                AiEmpSupport::now(),
                $taskId,
            ]);
            AiEmpJournal::add(
                $employeeId,
                'state_note',
                'QA defer simulated',
                'due_at=' . $deferUntil . ' ' . AiEmpSupport::str($reason, 200),
                '',
                0,
                0
            );
            return;
        }
        Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = ?, DEFER_UNTIL = ?, LEASE_ID = '', LEASE_EXPIRES_AT = 0, UPDATED_AT = ?
             WHERE ID = ?"
        )->execute([$deferUntil > 0 ? 'deferred' : 'pending', $deferUntil, AiEmpSupport::now(), $taskId]);
        AiEmpJournal::add($employeeId, 'state_note', 'Task released', AiEmpSupport::str($reason, 255), '', 0, 0);
        if ($deferUntil <= 0) {
            AiEmpWake::kick($employeeId);
        }
    }

    /** The runtime needs a human answer: the task waits for an event, the manager is notified. */
    public static function askManager(array $emp, int $taskId, string $leaseId, string $question): void
    {
        $employeeId = (int)$emp['ID'];
        self::assertLease($employeeId, $taskId, $leaseId);
        $question = AiEmpSupport::str($question, 500);
        AiEmpSecretGuard::assertClean([$question]);
        Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'waiting_event', WAIT_EVENT_NOTE = ?, LEASE_ID = '',
                    LEASE_EXPIRES_AT = 0, UPDATED_AT = ? WHERE ID = ?"
        )->execute([$question, AiEmpSupport::now(), $taskId]);
        $askRow = self::find($employeeId, $taskId);
        AiEmpWake::kick($employeeId); // the slot is free: next queued task may go out
        AiEmpJournal::add($employeeId, 'help_request', 'Question to manager', $question, '', (int)($askRow['NEWS_ID'] ?? 0), 0);
        EventBus::emit('ai_employees.help_requested', [
            'employee_id' => $employeeId,
            'task_id' => $taskId,
            'reason' => 'question',
            'title' => (string)($askRow['title'] ?? ''),
            'question' => $question,
        ]);
    }

    /**
     * Manager answer re-opens a task that waits for an answer (waiting_event). The answer text is
     * appended to PROGRESS_MD, which the runtime receives with the claimed task.
     */
    public static function answer(int $employeeId, int $taskId, string $answer, int $actorUserId): void
    {
        $row = self::find($employeeId, $taskId);
        if ($row === null) {
            throw new AiEmpException('task_not_found', 404);
        }
        $answer = AiEmpSupport::str($answer, 500);
        if (trim($answer) === '') {
            throw new AiEmpException('answer_required', 400);
        }
        AiEmpSecretGuard::assertClean([$answer]);
        if ((string)$row['EXEC_STATUS'] !== 'waiting_event') {
            throw new AiEmpException('task_not_waiting', 409);
        }
        $question = (string)($row['WAIT_EVENT_NOTE'] ?? '');
        $progress = rtrim((string)($row['PROGRESS_MD'] ?? ''))
            . "\n\n### Manager answer (" . gmdate('Y-m-d H:i') . " UTC)\n"
            . ($question !== '' ? 'Q: ' . $question . "\n" : '') . 'A: ' . $answer;
        $st = Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'pending', WAIT_EVENT_NOTE = '', PROGRESS_MD = ?, UPDATED_AT = ?
             WHERE ID = ? AND EXEC_STATUS = 'waiting_event'"
        );
        $st->execute([ltrim($progress), AiEmpSupport::now(), $taskId]);
        if ($st->rowCount() < 1) {
            throw new AiEmpException('task_not_waiting', 409);
        }
        AiEmpJournal::add($employeeId, 'state_note', 'Manager answer', $answer, '', (int)($row['NEWS_ID'] ?? 0), $actorUserId);
        EventBus::emit('ai_employees.task.answered', [
            'employee_id' => $employeeId,
            'task_id' => $taskId,
            'decided_by' => $actorUserId,
        ]);
        // The manager answered: hand the task (with the answer in its progress) back to the runtime.
        AiEmpWake::kick($employeeId);
    }

    /** Task by id regardless of employee (manager-side lookups). @return array<string,mixed>|null */
    public static function findById(int $taskId): ?array
    {
        if ($taskId < 1 || !Database::tableExists('base_ai_emp_task_leases')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT t.*, n.NAME AS title, n.BIG AS body_md, n.DT_DEADLINE AS due_at
             FROM base_ai_emp_task_leases t LEFT JOIN base_news n ON n.ID = t.NEWS_ID WHERE t.ID = ? LIMIT 1'
        );
        $st->execute([$taskId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Tasks across employees for a manager: status = open|waiting|done|cancelled|<exec status>|''(all).
     *
     * @param array{employee_id?:int,status?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function listForManager(array $opts = []): array
    {
        if (!Database::tableExists('base_ai_emp_task_leases')) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        $employeeId = AiEmpSupport::int($opts['employee_id'] ?? 0, 0, PHP_INT_MAX, 0);
        if ($employeeId > 0) {
            $where[] = 't.EMPLOYEE_ID = ?';
            $params[] = $employeeId;
        }
        $status = trim((string)($opts['status'] ?? ''));
        if ($status === 'open') {
            $where[] = 't.EXEC_STATUS IN (' . implode(',', array_fill(0, count(self::OPEN_STATUSES), '?')) . ')';
            array_push($params, ...self::OPEN_STATUSES);
        } elseif ($status === 'waiting') {
            $where[] = "t.EXEC_STATUS IN ('waiting_event','waiting_approval')";
        } elseif ($status !== '') {
            $where[] = 't.EXEC_STATUS = ?';
            $params[] = mb_substr($status, 0, 24, 'UTF-8');
        }
        $sqlWhere = implode(' AND ', $where);
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT COUNT(*) FROM base_ai_emp_task_leases t WHERE $sqlWhere");
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $limit = AiEmpSupport::int($opts['limit'] ?? 20, 1, 100, 20);
        $offset = AiEmpSupport::int($opts['offset'] ?? 0, 0, 1000000, 0);
        $st = $pdo->prepare(
            "SELECT t.ID, t.EMPLOYEE_ID, t.NEWS_ID, t.EXEC_STATUS, t.PRIORITY, t.WAIT_EVENT_NOTE, t.UNCERTAIN_EXTERNAL_OP,
                    t.RESULT_MD, t.LEASE_RUNTIME, t.LEASE_EXPIRES_AT, t.CREATED_AT, t.UPDATED_AT,
                    n.NAME AS title, u.name AS employee_name
             FROM base_ai_emp_task_leases t
             LEFT JOIN base_news n ON n.ID = t.NEWS_ID
             LEFT JOIN base_ai_employees e ON e.ID = t.EMPLOYEE_ID
             LEFT JOIN base_users u ON u.id = e.USER_ID
             WHERE $sqlWhere ORDER BY t.PRIORITY DESC, t.ID DESC LIMIT $limit OFFSET $offset"
        );
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /**
     * Manager cancels a task that is not finished. A held lease is dropped, so the runtime's next
     * renew/checkpoint fails with lease_lost and it stops working on the task.
     */
    public static function cancel(int $employeeId, int $taskId, string $reason, int $actorUserId): void
    {
        $row = self::find($employeeId, $taskId);
        if ($row === null) {
            throw new AiEmpException('task_not_found', 404);
        }
        if (in_array((string)$row['EXEC_STATUS'], ['done', 'cancelled'], true)) {
            throw new AiEmpException('task_already_finished', 409);
        }
        $st = Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'cancelled', LEASE_ID = '', LEASE_EXPIRES_AT = 0,
                    EXTERNAL_OP_IN_FLIGHT = 0, WAIT_EVENT_NOTE = '', UPDATED_AT = ?
             WHERE ID = ? AND EXEC_STATUS NOT IN ('done','cancelled')"
        );
        $st->execute([AiEmpSupport::now(), $taskId]);
        if ($st->rowCount() < 1) {
            throw new AiEmpException('task_already_finished', 409);
        }
        AiEmpJournal::add(
            $employeeId,
            'state_note',
            'Task cancelled',
            AiEmpSupport::str($reason, 255),
            '',
            (int)($row['NEWS_ID'] ?? 0),
            $actorUserId
        );
    }

    /**
     * Cron sweep: expired leases go back to the queue, or to waiting_approval when an external
     * operation was in flight. Returns counts for the cron journal.
     *
     * @return array{requeued:int,uncertain:int}
     */
    public static function sweepExpired(): array
    {
        if (!Database::tableExists('base_ai_emp_task_leases')) {
            return ['requeued' => 0, 'uncertain' => 0];
        }
        $now = AiEmpSupport::now();
        $pdo = Database::pdo();
        $pick = $pdo->prepare(
            "SELECT ID, EMPLOYEE_ID FROM base_ai_emp_task_leases
             WHERE EXEC_STATUS = 'running' AND LEASE_EXPIRES_AT < ? AND EXTERNAL_OP_IN_FLIGHT = 1"
        );
        $pick->execute([$now]);
        $stuck = $pick->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $uncertain = $pdo->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'waiting_approval', UNCERTAIN_EXTERNAL_OP = 1,
                    LEASE_ID = '', LEASE_EXPIRES_AT = 0, UPDATED_AT = ?
             WHERE ID = ? AND EXEC_STATUS = 'running' AND LEASE_EXPIRES_AT < ? AND EXTERNAL_OP_IN_FLIGHT = 1"
        );
        $nUncertain = 0;
        foreach ($stuck as $s) {
            $uncertain->execute([$now, (int)$s['ID'], $now]);
            if ($uncertain->rowCount() < 1) {
                continue;
            }
            $nUncertain++;
            $stuckRow = self::findById((int)$s['ID']);
            AiEmpJournal::add((int)$s['EMPLOYEE_ID'], 'help_request', 'Uncertain external operation', 'Task #' . (int)$s['ID'], '', (int)($stuckRow['NEWS_ID'] ?? 0), 0);
            EventBus::emit('ai_employees.help_requested', [
                'employee_id' => (int)$s['EMPLOYEE_ID'],
                'task_id' => (int)$s['ID'],
                'reason' => 'uncertain_external_op',
                'title' => (string)($stuckRow['title'] ?? ''),
                'question' => '',
            ]);
        }
        $pickRq = $pdo->prepare(
            "SELECT ID, EMPLOYEE_ID FROM base_ai_emp_task_leases
             WHERE EXEC_STATUS = 'running' AND LEASE_EXPIRES_AT < ? AND EXTERNAL_OP_IN_FLIGHT = 0"
        );
        $pickRq->execute([$now]);
        $toRequeue = $pickRq->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $requeue = $pdo->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'pending', LEASE_ID = '', LEASE_EXPIRES_AT = 0, UPDATED_AT = ?
             WHERE ID = ? AND EXEC_STATUS = 'running' AND LEASE_EXPIRES_AT < ? AND EXTERNAL_OP_IN_FLIGHT = 0"
        );
        $nRequeued = 0;
        foreach ($toRequeue as $s) {
            $requeue->execute([$now, (int)$s['ID'], $now]);
            if ($requeue->rowCount() < 1) {
                continue;
            }
            $nRequeued++;
            AiEmpJournal::add(
                (int)$s['EMPLOYEE_ID'],
                'state_note',
                'Lease expired — requeued',
                'Task #' . (int)$s['ID'] . ': runtime did not complete or renew before lease TTL; back to queue.',
                '',
                0,
                0
            );
        }
        return ['requeued' => $nRequeued, 'uncertain' => $nUncertain];
    }

    /** Manager resolves an uncertain external operation: confirm it did not happen (retry) or it did (close). */
    public static function resolveUncertain(int $employeeId, int $taskId, string $resolution, int $actorUserId): void
    {
        $row = self::find($employeeId, $taskId);
        if ($row === null) {
            throw new AiEmpException('task_not_found', 404);
        }
        if (!in_array($resolution, ['retry', 'close'], true)) {
            throw new AiEmpException('resolution_invalid', 400);
        }
        if ((int)$row['UNCERTAIN_EXTERNAL_OP'] !== 1) {
            throw new AiEmpException('task_not_uncertain', 409);
        }
        $status = $resolution === 'retry' ? 'pending' : 'done';
        $st = Database::pdo()->prepare(
            'UPDATE base_ai_emp_task_leases SET EXEC_STATUS = ?, UNCERTAIN_EXTERNAL_OP = 0, EXTERNAL_OP_IN_FLIGHT = 0, UPDATED_AT = ?
             WHERE ID = ? AND UNCERTAIN_EXTERNAL_OP = 1'
        );
        $st->execute([$status, AiEmpSupport::now(), $taskId]);
        if ($st->rowCount() < 1) {
            throw new AiEmpException('task_not_uncertain', 409);
        }
        AiEmpJournal::add($employeeId, 'state_note', 'Uncertain op resolved: ' . $resolution, '#' . $taskId, '', 0, $actorUserId);
    }

    public static function employeeIdForLease(int $taskId): int
    {
        if ($taskId < 1 || !Database::tableExists('base_ai_emp_task_leases')) {
            return 0;
        }
        try {
            $st = Database::pdo()->prepare('SELECT EMPLOYEE_ID FROM base_ai_emp_task_leases WHERE ID = ? LIMIT 1');
            $st->execute([$taskId]);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}
