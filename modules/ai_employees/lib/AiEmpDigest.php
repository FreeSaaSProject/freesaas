<?php
declare(strict_types=1);

/**
 * Read-only manager summaries over the employee tables: «what is it doing now» for one employee and
 * a periodic digest for all. No text rendering here — channels (Max bot, assistant, UI) format it.
 */
final class AiEmpDigest
{
    /** LAST_ACTIVE_AT newer than this counts as online. */
    public const ONLINE_WINDOW = 900;

    /**
     * What one employee is doing right now.
     *
     * @return array{
     *   employee_id:int,status:string,presence:string,last_active_at:int,
     *   running:list<array<string,mixed>>,waiting:list<array<string,mixed>>,uncertain:list<array<string,mixed>>,
     *   pending_approvals:int,queued:int,recent:list<array<string,mixed>>
     * }
     */
    public static function now(int $employeeId): array
    {
        $emp = AiEmpEmployees::find($employeeId);
        $out = [
            'employee_id' => $employeeId,
            'status' => (string)($emp['STATUS'] ?? ''),
            'presence' => 'offline',
            'last_active_at' => (int)($emp['LAST_ACTIVE_AT'] ?? 0),
            'running' => [],
            'waiting' => [],
            'uncertain' => [],
            'pending_approvals' => 0,
            'queued' => 0,
            'recent' => [],
        ];
        if ($emp === null || !Database::tableExists('base_ai_emp_task_leases')) {
            return $out;
        }
        $now = AiEmpSupport::now();
        if ($out['last_active_at'] > 0 && $now - $out['last_active_at'] <= self::ONLINE_WINDOW) {
            $out['presence'] = 'online';
        } elseif ($out['last_active_at'] > 0) {
            $out['presence'] = 'idle';
        }
        $st = Database::pdo()->prepare(
            "SELECT t.ID, t.EXEC_STATUS, t.PRIORITY, t.WAIT_EVENT_NOTE, t.UNCERTAIN_EXTERNAL_OP, t.PROGRESS_MD,
                    t.LEASE_RUNTIME, t.UPDATED_AT, n.NAME AS title
             FROM base_ai_emp_task_leases t LEFT JOIN base_news n ON n.ID = t.NEWS_ID
             WHERE t.EMPLOYEE_ID = ? AND t.EXEC_STATUS IN ('pending','running','deferred','waiting_event','waiting_approval')
             ORDER BY t.PRIORITY DESC, t.ID ASC LIMIT 100"
        );
        $st->execute([$employeeId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $t) {
            $row = [
                'id' => (int)$t['ID'],
                'title' => (string)$t['title'],
                'status' => (string)$t['EXEC_STATUS'],
                'priority' => (int)$t['PRIORITY'],
                'question' => (string)$t['WAIT_EVENT_NOTE'],
                'progress' => AiEmpSupport::str(self::tail((string)$t['PROGRESS_MD'], 300), 300),
                'runtime' => (string)$t['LEASE_RUNTIME'],
                'updated_at' => (int)$t['UPDATED_AT'],
            ];
            if ((int)$t['UNCERTAIN_EXTERNAL_OP'] === 1) {
                $out['uncertain'][] = $row;
            } elseif ($row['status'] === 'running') {
                $out['running'][] = $row;
            } elseif ($row['status'] === 'waiting_event') {
                $out['waiting'][] = $row;
            } elseif ($row['status'] === 'pending' || $row['status'] === 'deferred') {
                $out['queued']++;
            }
        }
        $st = Database::pdo()->prepare(
            "SELECT COUNT(*) FROM base_ai_emp_approvals WHERE EMPLOYEE_ID = ? AND STATUS = 'pending'"
        );
        $st->execute([$employeeId]);
        $out['pending_approvals'] = (int)$st->fetchColumn();
        foreach (AiEmpJournal::list($employeeId, 3) as $j) {
            $out['recent'][] = [
                'id' => (int)$j['ID'],
                'type' => (string)$j['ENTRY_TYPE'],
                'title' => (string)$j['TITLE'],
                'summary' => AiEmpSupport::str((string)$j['SUMMARY_MD'], 300),
                'created_at' => (int)$j['CREATED_AT'],
            ];
        }
        return $out;
    }

    /**
     * Digest of all non-archived employees over the window [$sinceTs, now].
     *
     * @return array{
     *   since:int,employees:list<array<string,mixed>>,
     *   totals:array{employees:int,pending_approvals:int,waiting:int,uncertain:int,done:int,reports:int}
     * }
     */
    public static function snapshot(int $sinceTs): array
    {
        $out = [
            'since' => $sinceTs,
            'employees' => [],
            'totals' => ['employees' => 0, 'pending_approvals' => 0, 'waiting' => 0, 'uncertain' => 0, 'done' => 0, 'reports' => 0],
        ];
        if (!AiEmpEmployees::tableReady() || !Database::tableExists('base_ai_emp_task_leases')) {
            return $out;
        }
        $pdo = Database::pdo();
        $emps = $pdo->query(
            "SELECT e.ID, e.UID, e.ROLE_TITLE, e.STATUS, e.LAST_ACTIVE_AT, e.MANAGER_USER_ID, u.name AS user_name
             FROM base_ai_employees e LEFT JOIN base_users u ON u.id = e.USER_ID
             WHERE e.STATUS <> 'archived' ORDER BY u.name ASC"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($emps === []) {
            return $out;
        }

        $count = static function (string $sql, array $params): array {
            $st = Database::pdo()->prepare($sql);
            $st->execute($params);
            $map = [];
            foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as $r) {
                $map[(int)$r[0]] = (int)$r[1];
            }
            return $map;
        };
        $pending = $count(
            "SELECT EMPLOYEE_ID, COUNT(*) FROM base_ai_emp_approvals WHERE STATUS = 'pending' GROUP BY EMPLOYEE_ID",
            []
        );
        $waiting = $count(
            "SELECT EMPLOYEE_ID, COUNT(*) FROM base_ai_emp_task_leases
             WHERE EXEC_STATUS IN ('waiting_event','waiting_approval') AND UNCERTAIN_EXTERNAL_OP = 0 GROUP BY EMPLOYEE_ID",
            []
        );
        $uncertain = $count(
            "SELECT EMPLOYEE_ID, COUNT(*) FROM base_ai_emp_task_leases WHERE UNCERTAIN_EXTERNAL_OP = 1 GROUP BY EMPLOYEE_ID",
            []
        );
        $open = $count(
            "SELECT EMPLOYEE_ID, COUNT(*) FROM base_ai_emp_task_leases
             WHERE EXEC_STATUS IN ('pending','running','deferred') GROUP BY EMPLOYEE_ID",
            []
        );
        $done = $count(
            "SELECT EMPLOYEE_ID, COUNT(*) FROM base_ai_emp_task_leases
             WHERE EXEC_STATUS = 'done' AND UPDATED_AT >= ? GROUP BY EMPLOYEE_ID",
            [$sinceTs]
        );
        $reports = Database::tableExists('base_ai_emp_journal')
            ? $count(
                "SELECT EMPLOYEE_ID, COUNT(*) FROM base_ai_emp_journal
                 WHERE ENTRY_TYPE = 'report' AND CREATED_AT >= ? GROUP BY EMPLOYEE_ID",
                [$sinceTs]
            )
            : [];

        foreach ($emps as $e) {
            $id = (int)$e['ID'];
            $row = [
                'id' => $id,
                'uid' => (string)$e['UID'],
                'name' => (string)$e['user_name'],
                'role_title' => (string)$e['ROLE_TITLE'],
                'status' => (string)$e['STATUS'],
                'last_active_at' => (int)$e['LAST_ACTIVE_AT'],
                'manager_user_id' => (int)$e['MANAGER_USER_ID'],
                'open_tasks' => $open[$id] ?? 0,
                'waiting' => $waiting[$id] ?? 0,
                'uncertain' => $uncertain[$id] ?? 0,
                'pending_approvals' => $pending[$id] ?? 0,
                'done' => $done[$id] ?? 0,
                'reports' => $reports[$id] ?? 0,
            ];
            $out['employees'][] = $row;
            $out['totals']['employees']++;
            $out['totals']['pending_approvals'] += $row['pending_approvals'];
            $out['totals']['waiting'] += $row['waiting'];
            $out['totals']['uncertain'] += $row['uncertain'];
            $out['totals']['done'] += $row['done'];
            $out['totals']['reports'] += $row['reports'];
        }
        return $out;
    }

    /** Last $max characters of a long text (progress notes grow at the end). */
    private static function tail(string $text, int $max): string
    {
        $text = trim($text);
        if (mb_strlen($text, 'UTF-8') <= $max) {
            return $text;
        }
        return '…' . mb_substr($text, -$max, null, 'UTF-8');
    }
}
