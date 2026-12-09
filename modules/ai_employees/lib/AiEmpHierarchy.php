<?php
declare(strict_types=1);

/**
 * Multi-manager hierarchy (human + digital managers) with cycle protection,
 * configurable managerial triggers, dedupe/cooldown, and anti-loop wake dispatch.
 */
final class AiEmpHierarchy
{
    /** @var list<string> */
    public const ALL_TRIGGERS = [
        'approval_requested',
        'task_completed',
        'task_failed',
        'question_to_manager',
        'client_reply',
        'queue_empty',
    ];

    /** High-signal defaults for a new digital manager link. @var list<string> */
    public const DEFAULT_TRIGGERS = [
        'approval_requested',
        'task_failed',
        'question_to_manager',
        'client_reply',
    ];

    /** Triggers that use cooldown throttling to avoid token burn. @var list<string> */
    public const COOLDOWN_TRIGGERS = [
        'task_completed',
        'queue_empty',
    ];

    public static function tableReady(): bool
    {
        return Database::tableExists('base_ai_emp_managers');
    }

    /**
     * List all managers for an employee (explicit links + legacy MANAGER_USER_ID if not already linked).
     *
     * @return list<array<string,mixed>>
     */
    public static function listManagers(int $employeeId): array
    {
        $out = [];
        $seenUser = [];
        $seenEmp = [];
        if ($employeeId > 0 && self::tableReady()) {
            $st = Database::pdo()->prepare(
                'SELECT * FROM base_ai_emp_managers WHERE EMPLOYEE_ID = ? ORDER BY ID ASC'
            );
            $st->execute([$employeeId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $item = self::normalizeRow($row);
                $out[] = $item;
                if ($item['manager_employee_id'] > 0) {
                    $seenEmp[$item['manager_employee_id']] = true;
                }
                if ($item['manager_user_id'] > 0) {
                    $seenUser[$item['manager_user_id']] = true;
                }
            }
        }
        $emp = AiEmpEmployees::find($employeeId);
        $legacyUid = $emp !== null ? (int)($emp['MANAGER_USER_ID'] ?? 0) : 0;
        if ($legacyUid > 0 && empty($seenUser[$legacyUid])) {
            $out[] = [
                'id' => 0,
                'employee_id' => $employeeId,
                'manager_user_id' => $legacyUid,
                'manager_employee_id' => 0,
                'triggers' => self::DEFAULT_TRIGGERS,
                'cooldown_sec' => 300,
                'dry_run' => false,
                'legacy' => true,
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function listSubordinates(int $managerEmployeeId): array
    {
        if ($managerEmployeeId < 1 || !self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_ai_emp_managers WHERE MANAGER_EMPLOYEE_ID = ? ORDER BY EMPLOYEE_ID ASC'
        );
        $st->execute([$managerEmployeeId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[] = self::normalizeRow($row);
        }
        return $out;
    }

    /**
     * Find a specific digital-manager link (used for Dry Run enforcement).
     *
     * @return array<string,mixed>|null
     */
    public static function findDigitalLink(int $targetEmployeeId, int $managerEmployeeId): ?array
    {
        if ($targetEmployeeId < 1 || $managerEmployeeId < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_ai_emp_managers WHERE EMPLOYEE_ID = ? AND MANAGER_EMPLOYEE_ID = ? LIMIT 1'
        );
        $st->execute([$targetEmployeeId, $managerEmployeeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::normalizeRow($row) : null;
    }

    /**
     * Add or update a manager link without removing existing managers.
     * Forbids self-management and cycles in the digital-employee graph.
     *
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function addManager(int $employeeId, array $opts, int $actorUserId): array
    {
        if (!self::tableReady()) {
            throw new AiEmpException('hierarchy_table_missing', 503);
        }
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        $mgrEmpId = max(0, (int)($opts['manager_employee_id'] ?? 0));
        $mgrUserId = max(0, (int)($opts['manager_user_id'] ?? 0));
        if ($mgrEmpId > 0) {
            $mgrEmp = AiEmpEmployees::find($mgrEmpId);
            if ($mgrEmp === null) {
                throw new AiEmpException('manager_employee_not_found', 404);
            }
            if ($mgrEmpId === $employeeId) {
                throw new AiEmpException('hierarchy_self_manager', 400);
            }
            if (self::wouldCreateCycle($employeeId, $mgrEmpId)) {
                throw new AiEmpException('hierarchy_cycle', 400);
            }
            if ($mgrUserId < 1) {
                $mgrUserId = (int)($mgrEmp['USER_ID'] ?? 0);
            }
        }
        if ($mgrEmpId < 1 && $mgrUserId < 1) {
            throw new AiEmpException('manager_required', 400);
        }

        $triggers = self::normalizeTriggers($opts['triggers'] ?? self::DEFAULT_TRIGGERS);
        $cooldown = AiEmpSupport::int($opts['cooldown_sec'] ?? 300, 0, 86400, 300);
        // Default dry_run = 1 for digital managers (safe by default); 0 for humans.
        $dryRun = array_key_exists('dry_run', $opts)
            ? (AiEmpSupport::bool($opts['dry_run']) ? 1 : 0)
            : ($mgrEmpId > 0 ? 1 : 0);

        $now = AiEmpSupport::now();
        $trigJson = json_encode($triggers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT ID FROM base_ai_emp_managers
             WHERE EMPLOYEE_ID = ? AND MANAGER_USER_ID = ? AND MANAGER_EMPLOYEE_ID = ? LIMIT 1'
        );
        $st->execute([$employeeId, $mgrUserId, $mgrEmpId]);
        $existingId = (int)$st->fetchColumn();
        if ($existingId > 0) {
            $pdo->prepare(
                'UPDATE base_ai_emp_managers SET TRIGGERS_JSON = ?, COOLDOWN_SEC = ?, DRY_RUN = ?, UPDATED_AT = ? WHERE ID = ?'
            )->execute([$trigJson, $cooldown, $dryRun, $now, $existingId]);
            $id = $existingId;
        } else {
            $pdo->prepare(
                'INSERT INTO base_ai_emp_managers
                 (EMPLOYEE_ID, MANAGER_USER_ID, MANAGER_EMPLOYEE_ID, TRIGGERS_JSON, COOLDOWN_SEC, DRY_RUN, CREATED_AT, UPDATED_AT)
                 VALUES (?,?,?,?,?,?,?,?)'
            )->execute([$employeeId, $mgrUserId, $mgrEmpId, $trigJson, $cooldown, $dryRun, $now, $now]);
            $id = (int)$pdo->lastInsertId();
        }

        AiEmpJournal::add(
            $employeeId,
            'state_note',
            'Manager link saved',
            'mgr_emp=' . $mgrEmpId . ' mgr_user=' . $mgrUserId . ' dry_run=' . $dryRun,
            '',
            0,
            $actorUserId
        );
        $st = $pdo->prepare('SELECT * FROM base_ai_emp_managers WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::normalizeRow($row) : ['id' => $id];
    }

    public static function removeManager(int $employeeId, int $linkId, int $actorUserId): bool
    {
        if ($linkId < 1 || !self::tableReady()) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'DELETE FROM base_ai_emp_managers WHERE ID = ? AND EMPLOYEE_ID = ?'
        );
        $st->execute([$linkId, $employeeId]);
        if ($st->rowCount() > 0) {
            AiEmpJournal::add($employeeId, 'state_note', 'Manager link removed', 'link_id=' . $linkId, '', 0, $actorUserId);
            return true;
        }
        return false;
    }

    /**
     * Check whether adding edge (employeeId -> reports to -> managerEmployeeId) creates a cycle.
     */
    public static function wouldCreateCycle(int $employeeId, int $managerEmployeeId): bool
    {
        if ($employeeId === $managerEmployeeId) {
            return true;
        }
        if (!self::tableReady()) {
            return false;
        }
        $pdo = Database::pdo();
        $visited = [$employeeId => true];
        $queue = [$managerEmployeeId];
        while ($queue !== []) {
            $cur = array_shift($queue);
            if ($cur === $employeeId) {
                return true;
            }
            if (isset($visited[$cur])) {
                continue;
            }
            $visited[$cur] = true;
            $st = $pdo->prepare(
                'SELECT MANAGER_EMPLOYEE_ID FROM base_ai_emp_managers WHERE EMPLOYEE_ID = ? AND MANAGER_EMPLOYEE_ID > 0'
            );
            $st->execute([$cur]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $next) {
                $next = (int)$next;
                if ($next > 0) {
                    $queue[] = $next;
                }
            }
        }
        return false;
    }

    /**
     * Notify digital managers subscribed to $trigger for $employeeId.
     * Human managers keep their existing notifications untouched.
     *
     * @param array<string,mixed> $ctx keys: entity_key, title, body, priority, source_kind
     * @return array{woken:int,skipped:int}
     */
    public static function notifyManagers(int $employeeId, string $trigger, array $ctx): array
    {
        $out = ['woken' => 0, 'skipped' => 0];
        if ($employeeId < 1 || !self::tableReady() || !in_array($trigger, self::ALL_TRIGGERS, true)) {
            return $out;
        }
        // Anti-loop: tasks originated from a supervisor trigger never cascade upward.
        if ((string)($ctx['source_kind'] ?? '') === 'supervisor_trigger') {
            $out['skipped']++;
            return $out;
        }
        $managers = self::listManagers($employeeId);
        if ($managers === []) {
            return $out;
        }
        $entityKey = substr(trim((string)($ctx['entity_key'] ?? '')), 0, 128);
        if ($entityKey === '') {
            $entityKey = $trigger . ':' . $employeeId;
        }
        $priority = AiEmpSupport::int($ctx['priority'] ?? 70, 1, 100, 70);
        $title = trim((string)($ctx['title'] ?? ('Subordinate #' . $employeeId . ': ' . $trigger)));
        $body = trim((string)($ctx['body'] ?? ''));

        foreach ($managers as $m) {
            $mgrEmpId = (int)($m['manager_employee_id'] ?? 0);
            if ($mgrEmpId < 1 || $mgrEmpId === $employeeId) {
                continue;
            }
            $triggers = is_array($m['triggers'] ?? null) ? $m['triggers'] : [];
            if (!in_array($trigger, $triggers, true)) {
                $out['skipped']++;
                continue;
            }
            $cooldown = in_array($trigger, self::COOLDOWN_TRIGGERS, true)
                ? max(60, (int)($m['cooldown_sec'] ?? 300))
                : 0;
            if (!self::claimDedupe($mgrEmpId, $trigger, $entityKey, $cooldown)) {
                $out['skipped']++;
                continue;
            }
            $dryNote = !empty($m['dry_run'])
                ? "\n\n[DRY RUN MODE ACTIVE] Server blocks mutating actions on subordinate #" . $employeeId
                  . ". Analyze and submit recommendations; they will be recorded for human review."
                : '';
            try {
                $res = AiEmpWake::event(
                    $mgrEmpId,
                    '[Sub #' . $employeeId . '] ' . $title,
                    $body . $dryNote,
                    $priority
                );
                $tid = (int)($res['task_id'] ?? 0);
                if ($tid > 0 && Database::columnExists('base_ai_emp_task_leases', 'SOURCE_KIND')) {
                    Database::pdo()->prepare(
                        "UPDATE base_ai_emp_task_leases SET SOURCE_KIND = 'supervisor_trigger' WHERE ID = ?"
                    )->execute([$tid]);
                }
                $out['woken']++;
            } catch (Throwable $e) {
                error_log('[ai_employees] hierarchy wake mgr=' . $mgrEmpId . ' sub=' . $employeeId . ': ' . $e->getMessage());
                $out['skipped']++;
            }
        }
        return $out;
    }

    /**
     * Deduplicate (manager, trigger, entity_key). When cooldown > 0, allow re-fire after cooldown seconds.
     */
    private static function claimDedupe(int $mgrEmpId, string $trigger, string $entityKey, int $cooldownSec): bool
    {
        if (!Database::tableExists('base_ai_emp_trigger_dedupe')) {
            return true;
        }
        $now = AiEmpSupport::now();
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT ID, LAST_FIRED_AT FROM base_ai_emp_trigger_dedupe
             WHERE MANAGER_EMPLOYEE_ID = ? AND TRIGGER_KEY = ? AND ENTITY_KEY = ? LIMIT 1'
        );
        $st->execute([$mgrEmpId, $trigger, $entityKey]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            if ($cooldownSec <= 0) {
                return false;
            }
            $last = (int)($row['LAST_FIRED_AT'] ?? 0);
            if ($now - $last < $cooldownSec) {
                return false;
            }
            $pdo->prepare('UPDATE base_ai_emp_trigger_dedupe SET LAST_FIRED_AT = ? WHERE ID = ?')
                ->execute([$now, (int)$row['ID']]);
            return true;
        }
        try {
            $pdo->prepare(
                'INSERT INTO base_ai_emp_trigger_dedupe (MANAGER_EMPLOYEE_ID, TRIGGER_KEY, ENTITY_KEY, LAST_FIRED_AT)
                 VALUES (?,?,?,?)'
            )->execute([$mgrEmpId, $trigger, $entityKey, $now]);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    public static function normalizeTriggers($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : array_map('trim', explode(',', $raw));
        }
        if (!is_array($raw)) {
            return self::DEFAULT_TRIGGERS;
        }
        $out = [];
        foreach ($raw as $t) {
            $t = trim((string)$t);
            if ($t !== '' && in_array($t, self::ALL_TRIGGERS, true)) {
                $out[$t] = $t;
            }
        }
        return array_values($out);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function normalizeRow(array $row): array
    {
        return [
            'id' => (int)($row['ID'] ?? 0),
            'employee_id' => (int)($row['EMPLOYEE_ID'] ?? 0),
            'manager_user_id' => (int)($row['MANAGER_USER_ID'] ?? 0),
            'manager_employee_id' => (int)($row['MANAGER_EMPLOYEE_ID'] ?? 0),
            'triggers' => self::normalizeTriggers($row['TRIGGERS_JSON'] ?? null),
            'cooldown_sec' => (int)($row['COOLDOWN_SEC'] ?? 300),
            'dry_run' => !empty($row['DRY_RUN']),
            'legacy' => false,
        ];
    }
}
