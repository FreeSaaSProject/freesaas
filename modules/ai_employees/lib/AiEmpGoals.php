<?php
declare(strict_types=1);

/**
 * Goals / KPI of an employee (base_ai_emp_goals).
 * Metric kinds: manual (value set by a person or the runtime), crm_deals_count / crm_deals_amount
 * (computed from won deals of the employee's staff user), bi_recipe (stored only; a BI recipe
 * value is pulled once the BI engine is wired, never guessed).
 */
final class AiEmpGoals
{
    /** @return list<array<string,mixed>> */
    public static function activeFor(int $employeeId, int $limit = 10): array
    {
        if (!Database::tableExists('base_ai_emp_goals')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            "SELECT ID, TITLE, DESCRIPTION_MD, PRIORITY, DUE_AT, METRIC_KIND, TARGET_VALUE, CURRENT_VALUE, CONSTRAINTS_MD, VERSION, UPDATED_AT
             FROM base_ai_emp_goals WHERE EMPLOYEE_ID = ? AND STATUS = 'active'
             ORDER BY PRIORITY DESC, ID ASC LIMIT " . AiEmpSupport::int($limit, 1, 50, 10)
        );
        $st->execute([$employeeId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string,mixed>> */
    public static function listAll(int $employeeId): array
    {
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_ai_emp_goals WHERE EMPLOYEE_ID = ? ORDER BY STATUS ASC, PRIORITY DESC, ID ASC LIMIT 100'
        );
        $st->execute([$employeeId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string,mixed>|null */
    public static function find(int $employeeId, int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_ai_emp_goals WHERE ID = ? AND EMPLOYEE_ID = ? LIMIT 1');
        $st->execute([$id, $employeeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** Version marker for context deltas. */
    public static function version(int $employeeId): int
    {
        if (!Database::tableExists('base_ai_emp_goals')) {
            return 0;
        }
        $st = Database::pdo()->prepare('SELECT COALESCE(MAX(UPDATED_AT), 0) + COUNT(*) FROM base_ai_emp_goals WHERE EMPLOYEE_ID = ?');
        $st->execute([$employeeId]);
        return (int)$st->fetchColumn();
    }

    /**
     * Create or update a goal. Only managers change targets and constraints; the runtime may only
     * report manual progress (see setProgress).
     *
     * @param array<string,mixed> $data
     * @return array{id:int}
     */
    public static function save(int $employeeId, array $data, int $id = 0): array
    {
        $title = AiEmpSupport::str($data['title'] ?? '', 255);
        if ($title === '' && $id === 0) {
            throw new AiEmpException('title_required', 400);
        }
        $kind = AiEmpSupport::str($data['metric_kind'] ?? 'manual', 32);
        if (!in_array($kind, AiEmpSupport::METRIC_KINDS, true)) {
            throw new AiEmpException('metric_kind_invalid', 400);
        }
        $params = is_array($data['metric_params'] ?? null) ? $data['metric_params'] : [];
        $desc = AiEmpSupport::str($data['description_md'] ?? '', 0);
        $constraints = AiEmpSupport::str($data['constraints_md'] ?? '', 0);
        AiEmpSecretGuard::assertClean([$title, $desc, $constraints]);
        $target = (float)($data['target_value'] ?? 0);
        $priority = AiEmpSupport::int($data['priority'] ?? 50, 1, 100, 50);
        $due = AiEmpSupport::int($data['due_at'] ?? 0, 0, PHP_INT_MAX, 0);
        $status = AiEmpSupport::str($data['status'] ?? 'active', 16);
        if (!in_array($status, ['active', 'paused', 'done', 'dropped'], true)) {
            $status = 'active';
        }
        $now = AiEmpSupport::now();
        $pdo = Database::pdo();
        if ($id > 0) {
            if (self::find($employeeId, $id) === null) {
                throw new AiEmpException('goal_not_found', 404);
            }
            $pdo->prepare(
                'UPDATE base_ai_emp_goals SET TITLE = ?, DESCRIPTION_MD = ?, PRIORITY = ?, DUE_AT = ?, METRIC_KIND = ?,
                        METRIC_PARAMS_JSON = ?, TARGET_VALUE = ?, CONSTRAINTS_MD = ?, STATUS = ?, VERSION = VERSION + 1, UPDATED_AT = ?
                 WHERE ID = ? AND EMPLOYEE_ID = ?'
            )->execute([$title, $desc, $priority, $due, $kind, AiEmpSupport::json($params), $target, $constraints,
                $status, $now, $id, $employeeId]);
            self::refresh($employeeId, $id);
            return ['id' => $id];
        }
        $pdo->prepare(
            'INSERT INTO base_ai_emp_goals
             (EMPLOYEE_ID, TITLE, DESCRIPTION_MD, PRIORITY, DUE_AT, METRIC_KIND, METRIC_PARAMS_JSON, TARGET_VALUE,
              CURRENT_VALUE, CONSTRAINTS_MD, STATUS, VERSION, CREATED_AT, UPDATED_AT)
             VALUES (?,?,?,?,?,?,?,?,0,?,?,1,?,?)'
        )->execute([$employeeId, $title, $desc, $priority, $due, $kind, AiEmpSupport::json($params), $target,
            $constraints, $status, $now, $now]);
        $newId = (int)$pdo->lastInsertId();
        self::refresh($employeeId, $newId);
        return ['id' => $newId];
    }

    /** Runtime-reported progress for manual goals. */
    public static function setProgress(int $employeeId, int $id, float $value, string $note = ''): void
    {
        $row = self::find($employeeId, $id);
        if ($row === null) {
            throw new AiEmpException('goal_not_found', 404);
        }
        if ((string)$row['METRIC_KIND'] !== 'manual') {
            throw new AiEmpException('goal_metric_not_manual', 409);
        }
        Database::pdo()->prepare('UPDATE base_ai_emp_goals SET CURRENT_VALUE = ?, UPDATED_AT = ? WHERE ID = ? AND EMPLOYEE_ID = ?')
            ->execute([$value, AiEmpSupport::now(), $id, $employeeId]);
        if ($note !== '') {
            AiEmpJournal::add($employeeId, 'report', 'Goal progress: ' . (string)$row['TITLE'], $note, '', 0, 0);
        }
    }

    /**
     * Recompute CRM-backed metrics. Counts/sums only deals of the employee's staff user that were
     * won (stage semantic 'S') and closed within the optional period.
     */
    public static function refresh(int $employeeId, int $id): void
    {
        $row = self::find($employeeId, $id);
        if ($row === null) {
            return;
        }
        $kind = (string)$row['METRIC_KIND'];
        if ($kind !== 'crm_deals_count' && $kind !== 'crm_deals_amount') {
            return;
        }
        if (!Database::tableExists('base_crm_deals') || !Database::tableExists('base_crm_stages')) {
            return;
        }
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            return;
        }
        $params = AiEmpSupport::decode((string)($row['METRIC_PARAMS_JSON'] ?? ''));
        $since = AiEmpSupport::int($params['since_ts'] ?? 0, 0, PHP_INT_MAX, 0);
        $where = "d.responsible_user_id = ? AND s.semantic = 'S' AND d.closed_at >= ?";
        $args = [(int)$emp['USER_ID'], $since];
        $pipeline = AiEmpSupport::int($params['pipeline_id'] ?? 0, 0, PHP_INT_MAX, 0);
        if ($pipeline > 0) {
            $where .= ' AND d.pipeline_id = ?';
            $args[] = $pipeline;
        }
        $expr = $kind === 'crm_deals_amount' ? 'COALESCE(SUM(d.amount), 0)' : 'COUNT(*)';
        $st = Database::pdo()->prepare(
            "SELECT $expr FROM base_crm_deals d INNER JOIN base_crm_stages s ON s.id = d.stage_id WHERE $where"
        );
        $st->execute($args);
        $value = (float)$st->fetchColumn();
        Database::pdo()->prepare('UPDATE base_ai_emp_goals SET CURRENT_VALUE = ?, UPDATED_AT = ? WHERE ID = ? AND EMPLOYEE_ID = ?')
            ->execute([$value, AiEmpSupport::now(), $id, $employeeId]);
    }
}
