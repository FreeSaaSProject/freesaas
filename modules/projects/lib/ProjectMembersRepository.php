<?php
declare(strict_types=1);

final class ProjectMembersRepository
{
    public const ROLES = ['manager', 'member', 'observer'];

    public static function normalizeRole(string $role): string
    {
        $r = strtolower(trim($role));
        return in_array($r, self::ROLES, true) ? $r : 'member';
    }

    public static function isActiveMember(int $projectId, int $userId): bool
    {
        if ($projectId <= 0 || $userId <= 0) {
            return false;
        }
        $stmt = Database::pdo()->prepare(
            "SELECT 1 FROM base_project_members WHERE PROJECT_ID = ? AND USER_ID = ? AND STATUS = 'active' LIMIT 1"
        );
        $stmt->execute([$projectId, $userId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listForProject(int $projectId, bool $activeOnly = false): array
    {
        $sql = 'SELECT * FROM base_project_members WHERE PROJECT_ID = ?';
        if ($activeOnly) {
            $sql .= " AND STATUS = 'active'";
        }
        $sql .= " ORDER BY FIELD(STATUS, 'active', 'ended'), FIELD(ROLE, 'manager', 'member', 'observer'), ID ASC";
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute([$projectId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function saveMember(int $projectId, int $userId, int $aiEmployeeId, string $role, int $actorUserId): int
    {
        if ($userId <= 0 && $aiEmployeeId <= 0) {
            throw new InvalidArgumentException(t('projects.err.member_required'));
        }
        $role = self::normalizeRole($role);
        $pdo = Database::pdo();
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $pdo->prepare(
            "SELECT ID FROM base_project_members WHERE PROJECT_ID = ? AND USER_ID = ? AND AI_EMPLOYEE_ID = ? AND STATUS = 'active' LIMIT 1"
        );
        $stmt->execute([$projectId, max(0, $userId), max(0, $aiEmployeeId)]);
        $existingId = (int)$stmt->fetchColumn();
        if ($existingId > 0) {
            $upd = $pdo->prepare('UPDATE base_project_members SET ROLE = ?, UPDATED_AT = ? WHERE ID = ?');
            $upd->execute([$role, $now, $existingId]);
            return $existingId;
        }

        $ins = $pdo->prepare(
            "INSERT INTO base_project_members (PROJECT_ID, USER_ID, AI_EMPLOYEE_ID, ROLE, STATUS, STARTED_AT, ENDED_AT, CREATED_BY, CREATED_AT, UPDATED_AT)
             VALUES (?, ?, ?, ?, 'active', ?, NULL, ?, ?, ?)"
        );
        $ins->execute([
            $projectId,
            max(0, $userId),
            max(0, $aiEmployeeId),
            $role,
            $now,
            $actorUserId,
            $now,
            $now,
        ]);
        return (int)$pdo->lastInsertId();
    }

    public static function demoteManagerToMember(int $projectId, int $userId): void
    {
        if ($projectId <= 0 || $userId <= 0) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        Database::pdo()->prepare(
            "UPDATE base_project_members SET ROLE = 'member', UPDATED_AT = ?
             WHERE PROJECT_ID = ? AND USER_ID = ? AND AI_EMPLOYEE_ID = 0 AND STATUS = 'active' AND ROLE = 'manager'"
        )->execute([$now, $projectId, $userId]);
    }

    public static function endMembership(int $projectId, int $memberId): bool
    {
        $pdo = Database::pdo();
        $rowStmt = $pdo->prepare(
            "SELECT USER_ID, AI_EMPLOYEE_ID FROM base_project_members WHERE ID = ? AND PROJECT_ID = ? AND STATUS = 'active' LIMIT 1"
        );
        $rowStmt->execute([$memberId, $projectId]);
        $member = $rowStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($member)) {
            return false;
        }
        $uid = (int)$member['USER_ID'];
        if ($uid > 0 && (int)$member['AI_EMPLOYEE_ID'] === 0) {
            $pStmt = $pdo->prepare('SELECT MANAGER_USER_ID FROM base_projects WHERE ID = ? LIMIT 1');
            $pStmt->execute([$projectId]);
            $managerId = (int)$pStmt->fetchColumn();
            if ($managerId > 0 && $managerId === $uid) {
                throw new InvalidArgumentException(t('projects.err.cannot_remove_manager'));
            }
        }
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
            "UPDATE base_project_members SET STATUS = 'ended', ENDED_AT = ?, UPDATED_AT = ? WHERE ID = ? AND PROJECT_ID = ? AND STATUS = 'active'"
        );
        $stmt->execute([$now, $now, $memberId, $projectId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Optional AI employees list when ai_employees module is enabled.
     *
     * @return array<int,string> id => name
     */
    public static function listAiEmployees(): array
    {
        if (!ModuleManager::isEnabled('ai_employees')) {
            return [];
        }
        try {
            $stmt = Database::pdo()->query("SELECT ID, NAME FROM base_ai_employees WHERE STATUS <> 'archived' ORDER BY NAME ASC");
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[(int)$r['ID']] = (string)$r['NAME'];
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }
}
