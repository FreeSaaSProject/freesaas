<?php
declare(strict_types=1);

/**
 * Approval centre: sensitive actions of an employee wait for a manager decision.
 * Requests are idempotent per employee + idempotency key, so a retried call after a worker failure
 * never produces a second outreach/financial action.
 */
final class AiEmpApprovals
{
    /**
     * @param array<string,mixed> $emp
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function request(array $emp, array $data): array
    {
        $employeeId = (int)$emp['ID'];
        $category = AiEmpSupport::str($data['category'] ?? 'other', 32);
        if (!in_array($category, AiEmpSupport::APPROVAL_CATEGORIES, true)) {
            throw new AiEmpException('category_invalid', 400);
        }
        $title = AiEmpSupport::str($data['title'] ?? '', 255);
        if ($title === '') {
            throw new AiEmpException('title_required', 400);
        }
        $summary = AiEmpSupport::str($data['summary_md'] ?? '', 0);
        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        AiEmpSecretGuard::assertClean([$title, $summary, AiEmpSupport::json($payload)]);
        $idem = AiEmpSupport::str($data['idempotency_key'] ?? '', 96);
        if ($idem === '') {
            throw new AiEmpException('idempotency_key_required', 400);
        }
        $existing = self::findByIdem($employeeId, $idem);
        if ($existing !== null) {
            return ['approval' => $existing, 'duplicate' => true];
        }
        $policy = AiEmpSupport::decode((string)($emp['APPROVAL_POLICY_JSON'] ?? ''));
        // Matrix: 'auto' lets the runtime proceed (recorded for the audit trail), anything else waits.
        $auto = (string)($policy[$category] ?? 'approval') === 'auto';
        $status = $auto ? 'approved' : 'pending';
        $now = AiEmpSupport::now();
        try {
            Database::pdo()->prepare(
                'INSERT INTO base_ai_emp_approvals
                 (EMPLOYEE_ID, NEWS_ID, CATEGORY, TITLE, SUMMARY_MD, PAYLOAD_JSON, ENTITY_TYPE, ENTITY_ID, STATUS,
                  MANAGER_DECISION_NOTE, DECIDED_BY, DECIDED_AT, IDEMPOTENCY_KEY, CREATED_AT)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $employeeId,
                max(0, AiEmpSupport::int($data['news_id'] ?? 0, 0, PHP_INT_MAX, 0)),
                $category,
                $title,
                $summary,
                AiEmpSupport::json($payload),
                AiEmpSupport::str($data['entity_type'] ?? '', 32),
                AiEmpSupport::int($data['entity_id'] ?? 0, 0, PHP_INT_MAX, 0),
                $status,
                $auto ? 'auto by policy' : '',
                0,
                $auto ? $now : 0,
                $idem,
                $now,
            ]);
        } catch (PDOException $e) {
            if (!str_contains($e->getMessage(), 'Duplicate')) {
                throw $e;
            }
            return ['approval' => self::findByIdem($employeeId, $idem), 'duplicate' => true];
        }
        $id = (int)Database::pdo()->lastInsertId();
        $row = self::find($id);
        AiEmpJournal::add($employeeId, 'state_note', 'Approval ' . $status, $title, '', 0, 0);
        EventBus::emit('ai_employees.approval.requested', [
            'approval_id' => $id,
            'employee_id' => $employeeId,
            'category' => $category,
            'status' => $status,
            'title' => $title,
            'summary' => AiEmpSupport::str($summary, 600),
        ]);
        if ($status === 'pending' && class_exists(AiEmpHierarchy::class, false)) {
            AiEmpHierarchy::notifyManagers($employeeId, 'approval_requested', [
                'entity_key' => 'approval:' . $id,
                'title' => 'Approval #' . $id . ': ' . $title,
                'body' => AiEmpSupport::str($summary, 800),
                'priority' => 80,
            ]);
        }
        return ['approval' => $row, 'duplicate' => false];
    }

    /**
     * Manager decision. Only pending requests can be decided; a decided request is final.
     *
     * @return array<string,mixed>
     */
    public static function decide(int $approvalId, string $decision, string $note, int $actorUserId, int $expectEmployeeId = 0): array
    {
        $row = self::find($approvalId);
        // $expectEmployeeId > 0 pins the card the decision is made on (POST /ai-employees/{id}).
        if ($row === null || ($expectEmployeeId > 0 && (int)$row['EMPLOYEE_ID'] !== $expectEmployeeId)) {
            throw new AiEmpException('approval_not_found', 404);
        }
        if ((string)$row['STATUS'] !== 'pending') {
            throw new AiEmpException('approval_already_decided', 409);
        }
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new AiEmpException('decision_invalid', 400);
        }
        $status = $decision === 'approve' ? 'approved' : 'rejected';
        $now = AiEmpSupport::now();
        $note = AiEmpSupport::str($note, 500);
        $st = Database::pdo()->prepare(
            'UPDATE base_ai_emp_approvals SET STATUS = ?, MANAGER_DECISION_NOTE = ?, DECIDED_BY = ?, DECIDED_AT = ?
             WHERE ID = ? AND STATUS = ?'
        );
        $st->execute([$status, $note, $actorUserId, $now, $approvalId, 'pending']);
        if ($st->rowCount() < 1) {
            // Lost a race with another manager (web UI vs Max): the first decision is final.
            throw new AiEmpException('approval_already_decided', 409);
        }
        AiEmpJournal::add((int)$row['EMPLOYEE_ID'], 'state_note', 'Approval ' . $status, (string)$row['TITLE'], '', 0, $actorUserId);
        if (class_exists(AiEmpRecommendations::class, false)) {
            AiEmpRecommendations::reconcileApproval($approvalId, $status, $actorUserId);
        }
        EventBus::emit('ai_employees.approval.decided', [
            'approval_id' => $approvalId,
            'employee_id' => (int)$row['EMPLOYEE_ID'],
            'status' => $status,
            'title' => (string)$row['TITLE'],
            'category' => (string)$row['CATEGORY'],
            'decided_by' => $actorUserId,
            'note' => $note,
        ]);
        return self::find($approvalId) ?? [];
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_ai_emp_approvals WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private static function findByIdem(int $employeeId, string $idem): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_ai_emp_approvals WHERE EMPLOYEE_ID = ? AND IDEMPOTENCY_KEY = ? LIMIT 1');
        $st->execute([$employeeId, $idem]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public static function list(int $employeeId, string $status = '', int $limit = 50): array
    {
        $where = 'EMPLOYEE_ID = ?';
        $params = [$employeeId];
        if ($status !== '') {
            $where .= ' AND STATUS = ?';
            $params[] = $status;
        }
        $st = Database::pdo()->prepare(
            "SELECT ID, CATEGORY, TITLE, STATUS, MANAGER_DECISION_NOTE, DECIDED_AT, CREATED_AT
             FROM base_ai_emp_approvals WHERE $where ORDER BY CREATED_AT DESC, ID DESC LIMIT " . AiEmpSupport::int($limit, 1, 200, 50)
        );
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Approval with the employee display name (manager-side). @return array<string,mixed>|null */
    public static function findWithEmployee(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT a.*, u.name AS employee_name FROM base_ai_emp_approvals a
             LEFT JOIN base_ai_employees e ON e.ID = a.EMPLOYEE_ID
             LEFT JOIN base_users u ON u.id = e.USER_ID WHERE a.ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** Manager inbox: all pending approvals across employees. @return list<array<string,mixed>> */
    public static function pendingAll(int $limit = 100): array
    {
        $st = Database::pdo()->prepare(
            "SELECT a.ID, a.EMPLOYEE_ID, a.CATEGORY, a.TITLE, a.SUMMARY_MD, a.CREATED_AT, u.name AS employee_name
             FROM base_ai_emp_approvals a
             LEFT JOIN base_ai_employees e ON e.ID = a.EMPLOYEE_ID
             LEFT JOIN base_users u ON u.id = e.USER_ID
             WHERE a.STATUS = 'pending' ORDER BY a.CREATED_AT ASC LIMIT " . AiEmpSupport::int($limit, 1, 500, 100)
        );
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function employeeId(int $approvalId): int
    {
        if ($approvalId < 1 || !Database::tableExists('base_ai_emp_approvals')) {
            return 0;
        }
        try {
            $st = Database::pdo()->prepare('SELECT EMPLOYEE_ID FROM base_ai_emp_approvals WHERE ID = ? LIMIT 1');
            $st->execute([$approvalId]);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}
