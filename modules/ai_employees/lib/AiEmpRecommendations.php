<?php
declare(strict_types=1);

/**
 * Dry Run recommendations journal for digital managers + comparison with actual human decisions.
 */
final class AiEmpRecommendations
{
    public const STATUSES = ['pending', 'matched', 'diverged', 'dismissed'];

    public static function tableReady(): bool
    {
        return Database::tableExists('base_ai_emp_recommendations');
    }

    /**
     * Record a recommendation intercepted in Dry Run mode (or submitted explicitly).
     *
     * @param array<string,mixed> $data
     */
    public static function record(int $managerEmployeeId, int $targetEmployeeId, array $data): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        $kind = substr(trim((string)($data['kind'] ?? 'other')), 0, 32);
        $entityType = substr(trim((string)($data['entity_type'] ?? '')), 0, 32);
        $entityId = max(0, (int)($data['entity_id'] ?? 0));
        $action = substr(trim((string)($data['proposed_action'] ?? '')), 0, 64);
        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $rationale = trim((string)($data['rationale_md'] ?? $data['note'] ?? $data['reason'] ?? ''));
        $now = AiEmpSupport::now();

        Database::pdo()->prepare(
            'INSERT INTO base_ai_emp_recommendations
             (MANAGER_EMPLOYEE_ID, TARGET_EMPLOYEE_ID, KIND, ENTITY_TYPE, ENTITY_ID,
              PROPOSED_ACTION, PAYLOAD_JSON, RATIONALE_MD, STATUS, HUMAN_DECISION, HUMAN_USER_ID, CREATED_AT, RESOLVED_AT)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0)'
        )->execute([
            $managerEmployeeId,
            $targetEmployeeId,
            $kind !== '' ? $kind : 'other',
            $entityType,
            $entityId,
            $action,
            $payloadJson,
            $rationale,
            'pending',
            '',
            0,
            $now,
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        AiEmpJournal::add(
            $managerEmployeeId,
            'state_note',
            'Dry Run recommendation #' . $id . ' (' . $action . ')',
            'Target #' . $targetEmployeeId . ($rationale !== '' ? ': ' . mb_substr($rationale, 0, 200) : ''),
            '',
            0,
            0
        );
        return $id;
    }

    /**
     * Compare pending recommendations for an approval against the actual human decision.
     */
    public static function reconcileApproval(int $approvalId, string $humanDecision, int $humanUserId): int
    {
        if ($approvalId < 1 || !self::tableReady()) {
            return 0;
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            "SELECT ID, PROPOSED_ACTION, PAYLOAD_JSON FROM base_ai_emp_recommendations
             WHERE ENTITY_TYPE = 'approval' AND ENTITY_ID = ? AND STATUS = 'pending'"
        );
        $st->execute([$approvalId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $now = AiEmpSupport::now();
        $updated = 0;
        foreach ($rows as $r) {
            $payload = json_decode((string)($r['PAYLOAD_JSON'] ?? ''), true);
            $recDecision = is_array($payload) ? strtolower(trim((string)($payload['decision'] ?? ''))) : '';
            $normHuman = strtolower(trim($humanDecision));
            $matched = ($recDecision === $normHuman)
                || ($recDecision === 'approve' && $normHuman === 'approved')
                || ($recDecision === 'reject' && $normHuman === 'rejected');
            $status = $matched ? 'matched' : 'diverged';
            $pdo->prepare(
                'UPDATE base_ai_emp_recommendations
                 SET STATUS = ?, HUMAN_DECISION = ?, HUMAN_USER_ID = ?, RESOLVED_AT = ?
                 WHERE ID = ?'
            )->execute([$status, substr($humanDecision, 0, 64), $humanUserId, $now, (int)$r['ID']]);
            $updated++;
        }
        return $updated;
    }

    /**
     * @param array{manager_employee_id?:int,target_employee_id?:int,status?:string,limit?:int} $opts
     * @return array{items:list<array<string,mixed>>,stats:array{total:int,pending:int,matched:int,diverged:int}}
     */
    public static function list(array $opts = []): array
    {
        $empty = ['items' => [], 'stats' => ['total' => 0, 'pending' => 0, 'matched' => 0, 'diverged' => 0]];
        if (!self::tableReady()) {
            return $empty;
        }
        $where = ['1=1'];
        $params = [];
        if (!empty($opts['manager_employee_id'])) {
            $where[] = 'MANAGER_EMPLOYEE_ID = ?';
            $params[] = (int)$opts['manager_employee_id'];
        }
        if (!empty($opts['target_employee_id'])) {
            $where[] = 'TARGET_EMPLOYEE_ID = ?';
            $params[] = (int)$opts['target_employee_id'];
        }
        $status = trim((string)($opts['status'] ?? ''));
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where[] = 'STATUS = ?';
            $params[] = $status;
        }
        $sqlWhere = implode(' AND ', $where);
        $limit = min(200, max(1, (int)($opts['limit'] ?? 50)));
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            "SELECT * FROM base_ai_emp_recommendations WHERE $sqlWhere ORDER BY CREATED_AT DESC, ID DESC LIMIT $limit"
        );
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $stats = ['total' => count($rows), 'pending' => 0, 'matched' => 0, 'diverged' => 0];
        foreach ($rows as $r) {
            $s = (string)($r['STATUS'] ?? '');
            if (isset($stats[$s])) {
                $stats[$s]++;
            }
        }
        return ['items' => $rows, 'stats' => $stats];
    }
}
