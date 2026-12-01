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
        $newsId = NewsRepository::create([
            'TYPE' => 2,
            'NAME' => $name,
            'BIG' => $body,
            'USERS_RESP' => '#' . (int)$emp['USER_ID'] . '#',
            'DT_DEADLINE' => AiEmpSupport::int($data['due_at'] ?? 0, 0, PHP_INT_MAX, 0),
            'PID' => AiEmpSupport::int($data['parent_news_id'] ?? 0, 0, PHP_INT_MAX, 0),
        ], $actorUserId);
        $now = AiEmpSupport::now();
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO base_ai_emp_task_leases
             (EMPLOYEE_ID, NEWS_ID, PARENT_NEWS_ID, GOAL_ID, EXEC_STATUS, PRIORITY, DEFER_UNTIL, CREATED_AT, UPDATED_AT)
             VALUES (?,?,?,?,?,?,0,?,?)'
        )->execute([
            (int)$emp['ID'],
            $newsId,
            AiEmpSupport::int($data['parent_news_id'] ?? 0, 0, PHP_INT_MAX, 0),
            AiEmpSupport::int($data['goal_id'] ?? 0, 0, PHP_INT_MAX, 0),
            'pending',
            AiEmpSupport::int($data['priority'] ?? 50, 1, 100, 50),
            $now,
            $now,
        ]);
        $taskId = (int)$pdo->lastInsertId();
        AiEmpJournal::add((int)$emp['ID'], 'state_note', 'Task assigned', $name, '', $newsId, $actorUserId);
        return ['task_id' => $taskId, 'news_id' => $newsId];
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
                    t.LEASE_RUNTIME, t.LEASE_EXPIRES_AT, n.NAME AS title, n.DT_DEADLINE AS due_at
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
                AiEmpJournal::add($employeeId, 'help_request', 'Uncertain external operation', 'Task #' . $taskId, '', 0, 0);
                EventBus::emit('ai_employees.help_requested', ['employee_id' => $employeeId, 'task_id' => $taskId, 'reason' => 'uncertain_external_op']);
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
        self::assertLease($employeeId, $taskId, $leaseId);
        AiEmpSecretGuard::assertClean([$progressMd]);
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

    public static function complete(array $emp, int $taskId, string $leaseId, string $resultMd): void
    {
        $employeeId = (int)$emp['ID'];
        self::assertLease($employeeId, $taskId, $leaseId);
        AiEmpSecretGuard::assertClean([$resultMd]);
        Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'done', RESULT_MD = ?, LEASE_ID = '', LEASE_EXPIRES_AT = 0,
                    EXTERNAL_OP_IN_FLIGHT = 0, UPDATED_AT = ? WHERE ID = ?"
        )->execute([AiEmpSupport::str($resultMd, 0), AiEmpSupport::now(), $taskId]);
        $row = self::find($employeeId, $taskId);
        AiEmpJournal::add($employeeId, 'report', 'Task done', (string)($row['title'] ?? ''), '', (int)($row['NEWS_ID'] ?? 0), 0);
    }

    /** Give the task back to the queue (no progress is lost; PROGRESS_MD stays). */
    public static function release(array $emp, int $taskId, string $leaseId, string $reason, int $deferUntil = 0): void
    {
        $employeeId = (int)$emp['ID'];
        $row = self::assertLease($employeeId, $taskId, $leaseId);
        if ((int)$row['EXTERNAL_OP_IN_FLIGHT'] === 1) {
            throw new AiEmpException('external_op_in_flight', 409);
        }
        Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = ?, DEFER_UNTIL = ?, LEASE_ID = '', LEASE_EXPIRES_AT = 0, UPDATED_AT = ?
             WHERE ID = ?"
        )->execute([$deferUntil > 0 ? 'deferred' : 'pending', max(0, $deferUntil), AiEmpSupport::now(), $taskId]);
        AiEmpJournal::add($employeeId, 'state_note', 'Task released', AiEmpSupport::str($reason, 255), '', 0, 0);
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
        AiEmpJournal::add($employeeId, 'help_request', 'Question to manager', $question, '', 0, 0);
        EventBus::emit('ai_employees.help_requested', ['employee_id' => $employeeId, 'task_id' => $taskId, 'reason' => 'question']);
    }

    /** Manager answer re-opens a waiting task. */
    public static function answer(int $employeeId, int $taskId, string $answer, int $actorUserId): void
    {
        $row = self::find($employeeId, $taskId);
        if ($row === null) {
            throw new AiEmpException('task_not_found', 404);
        }
        Database::pdo()->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'pending', WAIT_EVENT_NOTE = '', UPDATED_AT = ? WHERE ID = ?"
        )->execute([AiEmpSupport::now(), $taskId]);
        AiEmpJournal::add($employeeId, 'state_note', 'Manager answer', AiEmpSupport::str($answer, 255), '', 0, $actorUserId);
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
        $uncertain = $pdo->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'waiting_approval', UNCERTAIN_EXTERNAL_OP = 1,
                    LEASE_ID = '', LEASE_EXPIRES_AT = 0, UPDATED_AT = ?
             WHERE EXEC_STATUS = 'running' AND LEASE_EXPIRES_AT < ? AND EXTERNAL_OP_IN_FLIGHT = 1"
        );
        $uncertain->execute([$now, $now]);
        $nUncertain = $uncertain->rowCount();
        $requeue = $pdo->prepare(
            "UPDATE base_ai_emp_task_leases SET EXEC_STATUS = 'pending', LEASE_ID = '', LEASE_EXPIRES_AT = 0, UPDATED_AT = ?
             WHERE EXEC_STATUS = 'running' AND LEASE_EXPIRES_AT < ? AND EXTERNAL_OP_IN_FLIGHT = 0"
        );
        $requeue->execute([$now, $now]);
        return ['requeued' => $requeue->rowCount(), 'uncertain' => $nUncertain];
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
        $status = $resolution === 'retry' ? 'pending' : 'done';
        Database::pdo()->prepare(
            'UPDATE base_ai_emp_task_leases SET EXEC_STATUS = ?, UNCERTAIN_EXTERNAL_OP = 0, EXTERNAL_OP_IN_FLIGHT = 0, UPDATED_AT = ? WHERE ID = ?'
        )->execute([$status, AiEmpSupport::now(), $taskId]);
        AiEmpJournal::add($employeeId, 'state_note', 'Uncertain op resolved: ' . $resolution, '#' . $taskId, '', 0, $actorUserId);
    }
}
