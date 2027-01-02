<?php
declare(strict_types=1);

/** Digital employee cards (base_ai_employees). One card per base_users row; never SUPERADMIN roles. */
final class AiEmpEmployees
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_ai_employees');
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT e.*, u.name AS user_name, u.login AS user_login, u.enabled AS user_enabled, u.ID_STATUS AS user_status_id,
                    u.ID_STATUS2 AS user_status2_id
             FROM base_ai_employees e LEFT JOIN base_users u ON u.id = e.USER_ID WHERE e.ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Card by public uid (`ai-xxxxxxxxxxxx`). @return array<string,mixed>|null */
    public static function findByUid(string $uid): ?array
    {
        $uid = trim($uid);
        if ($uid === '' || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT ID FROM base_ai_employees WHERE UID = ? LIMIT 1');
        $st->execute([$uid]);
        $id = (int)$st->fetchColumn();
        return $id > 0 ? self::find($id) : null;
    }

    /**
     * Pause the employee and revoke every runtime token: the next call from any environment fails.
     * Shared by the card UI and the Max bot (two-step confirm there).
     */
    public static function emergencyStop(int $id, int $actorUserId, string $note = 'emergency stop'): void
    {
        self::setStatus($id, AiEmpSupport::STATUS_PAUSED, $actorUserId, $note);
        foreach (AiEmpTokens::listFor($id) as $t) {
            if ((int)$t['REVOKED_AT'] === 0) {
                AiEmpTokens::revoke($id, (int)$t['ID'], $actorUserId);
            }
        }
    }

    /** Card of the staff user (the token owner). @return array<string,mixed>|null */
    public static function findByUserId(int $userId): ?array
    {
        if ($userId < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT ID FROM base_ai_employees WHERE USER_ID = ? LIMIT 1');
        $st->execute([$userId]);
        $id = (int)$st->fetchColumn();
        return $id > 0 ? self::find($id) : null;
    }

    /**
     * @param array{q?:string,status?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(u.name LIKE ? OR e.ROLE_TITLE LIKE ? OR e.UID LIKE ?)';
            $like = '%' . AiEmpSupport::likeEscape($q) . '%';
            array_push($params, $like, $like, $like);
        }
        $status = trim((string)($opts['status'] ?? ''));
        if ($status !== '' && in_array($status, ['active', 'paused', 'disabled', 'archived'], true)) {
            $where[] = 'e.STATUS = ?';
            $params[] = $status;
        }
        $sqlWhere = implode(' AND ', $where);
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM base_ai_employees e LEFT JOIN base_users u ON u.id = e.USER_ID WHERE $sqlWhere"
        );
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $limit = AiEmpSupport::int($opts['limit'] ?? 50, 1, 200, 50);
        $offset = AiEmpSupport::int($opts['offset'] ?? 0, 0, 1000000, 0);
        $st = $pdo->prepare(
            "SELECT e.ID, e.UID, e.USER_ID, e.MANAGER_USER_ID, e.ROLE_TITLE, e.DEPARTMENT, e.STATUS, e.LAST_ACTIVE_AT, e.LAST_MCP_AT,
                    e.RUNTIME_LABEL, e.UPDATED_AT, u.name AS user_name, u.login AS user_login
             FROM base_ai_employees e LEFT JOIN base_users u ON u.id = e.USER_ID
             WHERE $sqlWhere ORDER BY e.STATUS ASC, u.name ASC LIMIT $limit OFFSET $offset"
        );
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /**
     * Staff users eligible to become digital employees (no superadmin roles, not already linked).
     *
     * @return list<array{id:int,name:string,login:string}>
     */
    public static function eligibleUsers(): array
    {
        if (!Database::tableExists('base_users')) {
            return [];
        }
        $rows = Database::pdo()->query(
            "SELECT u.id, u.name, u.login, u.ID_STATUS, u.ID_STATUS2
             FROM base_users u
             WHERE u.enabled = '1' AND u.id NOT IN (SELECT USER_ID FROM base_ai_employees)
             ORDER BY u.name ASC LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $r) {
            if (self::hasSuperadminStatus($r)) {
                continue;
            }
            $out[] = [
                'id' => (int)$r['id'],
                'name' => (string)$r['name'],
                'login' => (string)$r['login'],
                'status_id' => (int)($r['ID_STATUS'] ?? 0),
            ];
        }
        if (class_exists('EventBus', false)) {
            $payload = EventBus::emit('core.staff.rows', ['items' => $out]);
            if (is_array($payload) && isset($payload['items']) && is_array($payload['items'])) {
                $out = $payload['items'];
            }
        }
        return $out;
    }

    /** True if either role slot of the user carries SUPERADMIN_ACCESS (a digital employee never gets it). @param array<string,mixed> $user */
    public static function hasSuperadminStatus(array $user): bool
    {
        foreach (['ID_STATUS', 'ID_STATUS2'] as $key) {
            if (isset($user[$key]) && UsersRepository::statusIsSuperadmin((int)$user[$key])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Create a card for an existing staff user. Returns the new employee id.
     *
     * @param array<string,mixed> $data
     */
    public static function create(array $data, int $actorUserId): int
    {
        $userId = AiEmpSupport::int($data['user_id'] ?? 0, 0, PHP_INT_MAX, 0);
        if ($userId < 1) {
            throw new AiEmpException('user_id_required', 400);
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, ID_STATUS, ID_STATUS2 FROM base_users WHERE id = ? LIMIT 1');
        $st->execute([$userId]);
        $user = $st->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new AiEmpException('user_not_found', 404);
        }
        if (self::hasSuperadminStatus($user)) {
            // Plan rule: never give a digital employee a SUPERADMIN_ACCESS identity.
            throw new AiEmpException('superadmin_role_forbidden', 403);
        }
        $st = $pdo->prepare('SELECT COUNT(*) FROM base_ai_employees WHERE USER_ID = ?');
        $st->execute([$userId]);
        if ((int)$st->fetchColumn() > 0) {
            throw new AiEmpException('employee_exists', 409);
        }
        AiEmpSecretGuard::assertClean([
            (string)($data['persona_md'] ?? ''),
            (string)($data['instructions_md'] ?? ''),
            (string)($data['role_title'] ?? ''),
            (string)($data['department'] ?? ''),
        ]);
        $now = AiEmpSupport::now();
        $uid = AiEmpSupport::newUid();
        $st = $pdo->prepare(
            'INSERT INTO base_ai_employees
             (UID, USER_ID, MANAGER_USER_ID, ROLE_TITLE, DEPARTMENT, STATUS, TIMEZONE, LOCALE,
              APPROVAL_POLICY_JSON, PERSONA_PARAMS_JSON, PERSONA_MD, INSTRUCTIONS_META_JSON, INSTRUCTIONS_MD,
              DISCLOSE_AS_DIGITAL_SPECIALIST, ALLOW_SELF_PERSONA_EDIT, PERSONA_VERSION, INSTRUCTIONS_VERSION,
              CREATED_AT, UPDATED_AT)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,1,?,?)'
        );
        $st->execute([
            $uid,
            $userId,
            AiEmpSupport::int($data['manager_user_id'] ?? $actorUserId, 0, PHP_INT_MAX, $actorUserId),
            AiEmpSupport::str($data['role_title'] ?? '', 191),
            AiEmpSupport::str($data['department'] ?? '', 191),
            AiEmpSupport::STATUS_ACTIVE,
            AiEmpSupport::str($data['timezone'] ?? 'Europe/Moscow', 64),
            AiEmpSupport::str($data['locale'] ?? 'ru', 8),
            AiEmpSupport::json(self::defaultApprovalPolicy()),
            AiEmpSupport::json(['display_name' => AiEmpSupport::str($data['display_name'] ?? '', 191)]),
            AiEmpSupport::str($data['persona_md'] ?? '', 0),
            AiEmpSupport::json(['source' => 'manager']),
            AiEmpSupport::str($data['instructions_md'] ?? '', 0),
            AiEmpSupport::bool($data['disclose'] ?? true) ? 1 : 0,
            AiEmpSupport::bool($data['allow_self_persona_edit'] ?? false) ? 1 : 0,
            $now,
            $now,
        ]);
        $id = (int)$pdo->lastInsertId();
        AiEmpRevisions::record($id, 'persona', 0, 1, (string)($data['persona_md'] ?? ''), [], $actorUserId, AiEmpSupport::SOURCE_MANAGER, 'create');
        AiEmpRevisions::record($id, 'instructions', 0, 1, (string)($data['instructions_md'] ?? ''), [], $actorUserId, AiEmpSupport::SOURCE_MANAGER, 'create');
        AiEmpJournal::add($id, 'state_note', 'Card created', '', '', 0, $actorUserId);
        return $id;
    }

    /**
     * Update card fields (never identity or role). Persona/instructions have their own revisioned paths.
     *
     * @param array<string,mixed> $data
     */
    public static function updateCard(int $id, array $data, int $actorUserId): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new AiEmpException('not_found', 404);
        }
        $sets = [];
        $params = [];
        $map = [
            'role_title' => ['ROLE_TITLE', 191],
            'department' => ['DEPARTMENT', 191],
            'timezone' => ['TIMEZONE', 64],
            'locale' => ['LOCALE', 8],
            'schedule_json' => ['SCHEDULE_JSON', 0],
        ];
        foreach ($map as $key => [$col, $max]) {
            if (array_key_exists($key, $data)) {
                $sets[] = "$col = ?";
                $params[] = AiEmpSupport::str($data[$key], $max);
            }
        }
        if (array_key_exists('manager_user_id', $data)) {
            $sets[] = 'MANAGER_USER_ID = ?';
            $params[] = AiEmpSupport::int($data['manager_user_id'], 0, PHP_INT_MAX, 0);
        }
        if (array_key_exists('allow_self_persona_edit', $data)) {
            $sets[] = 'ALLOW_SELF_PERSONA_EDIT = ?';
            $params[] = AiEmpSupport::bool($data['allow_self_persona_edit']) ? 1 : 0;
        }
        if (array_key_exists('disclose', $data)) {
            // Digital-specialist disclosure toggle (plan: honest disclosure is configurable,
            // the no-fabrication and direct-question rules are not).
            $sets[] = 'DISCLOSE_AS_DIGITAL_SPECIALIST = ?';
            $params[] = AiEmpSupport::bool($data['disclose']) ? 1 : 0;
        }
        if (array_key_exists('approval_policy', $data) && is_array($data['approval_policy'])) {
            $sets[] = 'APPROVAL_POLICY_JSON = ?';
            $params[] = AiEmpSupport::json($data['approval_policy']);
        }
        if ($sets === []) {
            return;
        }
        $sets[] = 'UPDATED_AT = ?';
        $params[] = AiEmpSupport::now();
        $params[] = $id;
        Database::pdo()->prepare('UPDATE base_ai_employees SET ' . implode(', ', $sets) . ' WHERE ID = ?')->execute($params);
        AiEmpJournal::add($id, 'state_note', 'Card updated', implode(', ', array_keys($data)), '', 0, $actorUserId);
    }

    /** Change lifecycle status. paused/disabled/archived block all operations on behalf of the employee. */
    public static function setStatus(int $id, string $status, int $actorUserId, string $note = ''): void
    {
        if (!in_array($status, ['active', 'paused', 'disabled', 'archived'], true)) {
            throw new AiEmpException('status_invalid', 400);
        }
        $prev = self::find($id);
        if ($prev === null) {
            throw new AiEmpException('not_found', 404);
        }
        $before = (string)($prev['STATUS'] ?? '');
        Database::pdo()->prepare('UPDATE base_ai_employees SET STATUS = ?, UPDATED_AT = ? WHERE ID = ?')
            ->execute([$status, AiEmpSupport::now(), $id]);
        AiEmpJournal::add($id, 'state_note', 'Status: ' . $status, $note, '', 0, $actorUserId);
        if ($before !== $status) {
            EventBus::emit('ai_employees.status.changed', [
                'employee_id' => $id,
                'status' => $status,
                'previous' => $before,
                'actor_user_id' => $actorUserId,
                'note' => $note,
            ]);
        }
    }

    /** Heartbeat / MCP attach: record runtime metadata (not identity). */
    public static function touchRuntime(int $id, array $runtime, bool $mcp): void
    {
        $now = AiEmpSupport::now();
        $sets = ['LAST_ACTIVE_AT = ?'];
        $params = [$now];
        if ($mcp) {
            $sets[] = 'LAST_MCP_AT = ?';
            $params[] = $now;
        }
        if (isset($runtime['label'])) {
            $sets[] = 'RUNTIME_LABEL = ?';
            $params[] = AiEmpSupport::str($runtime['label'], 191);
        }
        if (isset($runtime['agent_name'])) {
            $sets[] = 'RUNTIME_AGENT_NAME = ?';
            $params[] = AiEmpSupport::str($runtime['agent_name'], 191);
        }
        if (isset($runtime['agent_version'])) {
            $sets[] = 'RUNTIME_AGENT_VERSION = ?';
            $params[] = AiEmpSupport::str($runtime['agent_version'], 64);
        }
        if (isset($runtime['meta']) && is_array($runtime['meta'])) {
            $sets[] = 'RUNTIME_META_JSON = ?';
            $params[] = AiEmpSupport::json($runtime['meta']);
        }
        $params[] = $id;
        Database::pdo()->prepare('UPDATE base_ai_employees SET ' . implode(', ', $sets) . ' WHERE ID = ?')->execute($params);
    }

    /** @return array<string,mixed> */
    public static function defaultApprovalPolicy(): array
    {
        // Autonomy matrix: sensitive categories always need a manager decision.
        return [
            'outreach' => 'approval',
            'proposal' => 'approval',
            'discount' => 'approval',
            'financial' => 'approval',
            'contract' => 'approval',
            'delete' => 'approval',
            'other' => 'approval',
        ];
    }

    /** Public card payload for APIs and UI (no secrets: tokens are separate). @return array<string,mixed> */
    public static function publicCard(array $row): array
    {
        return [
            'id' => (int)$row['ID'],
            'uid' => (string)$row['UID'],
            'user_id' => (int)$row['USER_ID'],
            'user_name' => (string)($row['user_name'] ?? ''),
            'user_login' => (string)($row['user_login'] ?? ''),
            'manager_user_id' => (int)$row['MANAGER_USER_ID'],
            'role_title' => (string)$row['ROLE_TITLE'],
            'department' => (string)$row['DEPARTMENT'],
            'status' => (string)$row['STATUS'],
            'timezone' => (string)$row['TIMEZONE'],
            'locale' => (string)$row['LOCALE'],
            'runtime_label' => (string)$row['RUNTIME_LABEL'],
            'runtime_agent_name' => (string)$row['RUNTIME_AGENT_NAME'],
            'last_active_at' => (int)$row['LAST_ACTIVE_AT'],
            'last_mcp_at' => (int)$row['LAST_MCP_AT'],
            'persona_version' => (int)$row['PERSONA_VERSION'],
            'instructions_version' => (int)$row['INSTRUCTIONS_VERSION'],
            'disclose_as_digital_specialist' => (int)$row['DISCLOSE_AS_DIGITAL_SPECIALIST'] === 1,
            'allow_self_persona_edit' => (int)$row['ALLOW_SELF_PERSONA_EDIT'] === 1,
            'approval_policy' => AiEmpSupport::decode((string)($row['APPROVAL_POLICY_JSON'] ?? '')),
            'schedule_json' => (string)($row['SCHEDULE_JSON'] ?? ''),
            'created_at' => (int)$row['CREATED_AT'],
            'updated_at' => (int)$row['UPDATED_AT'],
        ];
    }
}
