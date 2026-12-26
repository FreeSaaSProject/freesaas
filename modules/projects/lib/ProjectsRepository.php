<?php
declare(strict_types=1);

final class ProjectsRepository
{
    public const STATUSES = ['active', 'paused', 'completed', 'archived'];

    public static function normalizeStatus(string $status): string
    {
        $s = strtolower(trim($status));
        return in_array($s, self::STATUSES, true) ? $s : 'active';
    }

    public static function normalizeCode(string $raw, string $fallbackName = ''): string
    {
        $src = trim($raw) !== '' ? trim($raw) : trim($fallbackName);
        $map = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
            'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
            'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
            'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch',
            'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        ];
        $lower = mb_strtolower($src, 'UTF-8');
        $trans = strtr($lower, $map);
        $slug = (string)preg_replace('/[^a-z0-9_-]+/', '-', $trans);
        $slug = trim($slug, '-_');
        if ($slug === '') {
            $slug = 'project-' . substr(bin2hex(random_bytes(4)), 0, 8);
        }
        return substr($slug, 0, 72);
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    public static function parseAliases($raw): array
    {
        if (is_array($raw)) {
            $items = $raw;
        } else {
            $str = trim((string)$raw);
            if ($str === '') {
                return [];
            }
            $decoded = json_decode($str, true);
            if (is_array($decoded)) {
                $items = $decoded;
            } else {
                $items = preg_split('/[,;\n]+/u', $str) ?: [];
            }
        }
        $out = [];
        $seen = [];
        foreach ($items as $item) {
            $v = trim((string)$item);
            if ($v === '') {
                continue;
            }
            $k = mb_strtolower($v, 'UTF-8');
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = mb_substr($v, 0, 80, 'UTF-8');
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function hydrate(array $row): array
    {
        $aliases = [];
        if (isset($row['ALIASES_JSON']) && is_string($row['ALIASES_JSON']) && $row['ALIASES_JSON'] !== '') {
            $dec = json_decode($row['ALIASES_JSON'], true);
            if (is_array($dec)) {
                $aliases = array_values(array_filter(array_map('strval', $dec), static fn (string $s): bool => $s !== ''));
            }
        }
        $row['aliases'] = $aliases;
        return $row;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM base_projects WHERE ID = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function findByCode(string $code): ?array
    {
        $c = trim($code);
        if ($c === '') {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM base_projects WHERE CODE = ? LIMIT 1');
        $stmt->execute([$c]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::hydrate($row) : null;
    }

    /** Personal project: visible to its owner only, `projects.view_all` and SUPERADMIN_ACCESS do not open it. */
    public static function isPersonal(array $project): bool
    {
        return (int)($project['OWNER_USER_ID'] ?? 0) > 0;
    }

    public static function canUserAccess(array $project, int $userId, bool $hasViewAll): bool
    {
        if (self::isPersonal($project)) {
            return $userId > 0 && (int)$project['OWNER_USER_ID'] === $userId;
        }
        if ($hasViewAll) {
            return true;
        }
        if ($userId <= 0) {
            return false;
        }
        if ((int)($project['MANAGER_USER_ID'] ?? 0) === $userId) {
            return true;
        }
        if ((int)($project['CREATED_BY'] ?? 0) === $userId) {
            return true;
        }
        return ProjectMembersRepository::isActiveMember((int)$project['ID'], $userId);
    }

    /**
     * @param array<string,mixed> $filters
     * @return array{rows:list<array<string,mixed>>, total:int}
     */
    public static function listProjects(array $filters, int $viewerUserId, bool $hasViewAll): array
    {
        $pdo = Database::pdo();
        $where = ['p.OWNER_USER_ID IN (0, ' . max(0, $viewerUserId) . ')'];
        $params = [];

        $status = strtolower(trim((string)($filters['status'] ?? 'active')));
        if ($status !== '' && $status !== 'all' && in_array($status, self::STATUSES, true)) {
            $where[] = 'p.STATUS = ?';
            $params[] = $status;
        }

        $managerId = (int)($filters['manager_id'] ?? 0);
        if ($managerId > 0) {
            $where[] = 'p.MANAGER_USER_ID = ?';
            $params[] = $managerId;
        }

        $memberId = (int)($filters['member_id'] ?? 0);
        if ($memberId > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM base_project_members pm WHERE pm.PROJECT_ID = p.ID AND pm.USER_ID = ? AND pm.STATUS = \'active\')';
            $params[] = $memberId;
        }

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(p.NAME LIKE ? OR p.CODE LIKE ? OR p.ALIASES_JSON LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if (!$hasViewAll) {
            $where[] = '(p.OWNER_USER_ID > 0 OR p.MANAGER_USER_ID = ? OR p.CREATED_BY = ? OR EXISTS (SELECT 1 FROM base_project_members pmv WHERE pmv.PROJECT_ID = p.ID AND pmv.USER_ID = ? AND pmv.STATUS = \'active\'))';
            $params[] = $viewerUserId;
            $params[] = $viewerUserId;
            $params[] = $viewerUserId;
        }

        $whereSql = implode(' AND ', $where);
        $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM base_projects p WHERE ' . $whereSql);
        $cntStmt->execute($params);
        $total = (int)$cntStmt->fetchColumn();

        $limit = max(1, min(200, (int)($filters['limit'] ?? 50)));
        $offset = max(0, (int)($filters['offset'] ?? 0));

        $sql = 'SELECT p.*, (SELECT COUNT(*) FROM base_project_members pmc WHERE pmc.PROJECT_ID = p.ID AND pmc.STATUS = \'active\') AS ACTIVE_MEMBERS_COUNT '
            . 'FROM base_projects p WHERE ' . $whereSql
            . ' ORDER BY FIELD(p.STATUS, \'active\', \'paused\', \'completed\', \'archived\'), p.NAME ASC, p.ID ASC'
            . ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $rows[] = self::hydrate($row);
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Staff ids that actually appear in the projects visible to the viewer (for filter selectors).
     * Uses the same visibility as listProjects(), but ignores list filters so options stay stable.
     *
     * @return array{managers:list<int>, members:list<int>}
     */
    public static function visibleStaffIds(int $viewerId, bool $hasViewAll): array
    {
        $pdo = Database::pdo();
        $vis = 'p.OWNER_USER_ID = 0';
        $params = [];
        if (!$hasViewAll) {
            $vis = 'p.OWNER_USER_ID = 0 AND (p.MANAGER_USER_ID = ? OR p.CREATED_BY = ? OR EXISTS (SELECT 1 FROM base_project_members pmv WHERE pmv.PROJECT_ID = p.ID AND pmv.USER_ID = ? AND pmv.STATUS = \'active\'))';
            $params = [$viewerId, $viewerId, $viewerId];
        }

        $stmt = $pdo->prepare("SELECT DISTINCT p.MANAGER_USER_ID FROM base_projects p WHERE p.MANAGER_USER_ID > 0 AND {$vis}");
        $stmt->execute($params);
        $managers = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));

        $stmt = $pdo->prepare(
            "SELECT DISTINCT pm.USER_ID FROM base_project_members pm
             INNER JOIN base_projects p ON p.ID = pm.PROJECT_ID
             WHERE pm.STATUS = 'active' AND pm.USER_ID > 0 AND {$vis}"
        );
        $stmt->execute($params);
        $members = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));

        return ['managers' => $managers, 'members' => $members];
    }

    /**
     * Project filter selector options: only the given ids (plus the selected one, if it exists).
     * Non-active projects keep their status in the label so past data stays readable.
     *
     * @param list<int> $ids
     * @return array<int,string> id => label
     */
    public static function filterOptions(array $ids, int $selectedId = 0): array
    {
        $want = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $want[$id] = true;
            }
        }
        if ($selectedId > 0) {
            $want[$selectedId] = true;
        }
        if ($want === []) {
            return [];
        }
        $in = implode(',', array_map('intval', array_keys($want)));
        $rows = Database::pdo()->query("SELECT ID, NAME, STATUS FROM base_projects WHERE ID IN ({$in}) AND OWNER_USER_ID IN (0, " . max(0, Auth::userId()) . ')')->fetchAll() ?: [];
        $out = [];
        foreach ($rows as $r) {
            $label = (string)$r['NAME'];
            if ((string)$r['STATUS'] !== 'active') {
                $label .= ' (' . t('projects.status.' . (string)$r['STATUS']) . ')';
            }
            $out[(int)$r['ID']] = $label;
        }
        asort($out, SORT_STRING | SORT_FLAG_CASE);
        return $out;
    }

    /**
     * Exact normalized match against active projects (NAME, CODE, ALIASES_JSON).
     * Returns all matching projects (caller handles 0 = unknown, 1 = match, >1 = ambiguous).
     *
     * @return list<array<string,mixed>>
     */
    public static function matchActiveByNameOrAlias(string $token): array
    {
        $needle = self::normalizeToken($token);
        if ($needle === '') {
            return [];
        }
        $stmt = Database::pdo()->query("SELECT * FROM base_projects WHERE STATUS = 'active' AND OWNER_USER_ID = 0 ORDER BY ID ASC");
        $matches = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $p = self::hydrate($row);
            $candidates = [
                self::normalizeToken((string)$p['NAME']),
                self::normalizeToken((string)$p['CODE']),
            ];
            foreach ($p['aliases'] as $al) {
                $candidates[] = self::normalizeToken((string)$al);
            }
            if (in_array($needle, $candidates, true)) {
                $matches[] = $p;
            }
        }
        return $matches;
    }

    public static function normalizeToken(string $s): string
    {
        $s = trim($s);
        $s = (string)preg_replace('/\s+/u', ' ', $s);
        return mb_strtolower($s, 'UTF-8');
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function create(array $data, int $actorUserId): int
    {
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException(t('projects.err.name_required'));
        }
        $owner = !empty($data['personal']) ? $actorUserId : 0;
        if ($owner > 0) {
            // Codes are unique across the instance: a readable one would tell other users that the project exists.
            $data = ['code' => 'p' . $owner . '-' . bin2hex(random_bytes(8)), 'manager_user_id' => 0] + $data;
        }
        $code = self::normalizeCode((string)($data['code'] ?? ''), $name);
        if (self::findByCode($code) !== null) {
            if (trim((string)($data['code'] ?? '')) !== '') {
                throw new InvalidArgumentException(t('projects.err.code_taken'));
            }
            $code = substr($code, 0, 64) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        }

        $aliases = self::parseAliases($data['aliases'] ?? []);
        $status = self::normalizeStatus((string)($data['status'] ?? 'active'));
        $managerId = max(0, (int)($data['manager_user_id'] ?? 0));
        $startDate = self::normalizeDate($data['start_date'] ?? null);
        $plannedEnd = self::normalizeDate($data['planned_end_date'] ?? null);
        $actualEnd = self::normalizeDate($data['actual_end_date'] ?? null);
        $now = gmdate('Y-m-d H:i:s');

        $stmt = Database::pdo()->prepare(
            'INSERT INTO base_projects (CODE, NAME, ALIASES_JSON, DESCRIPTION, PARENT_ID, STATUS, MANAGER_USER_ID, START_DATE, PLANNED_END_DATE, ACTUAL_END_DATE, CREATED_BY, CREATED_AT, UPDATED_AT, OWNER_USER_ID, INSTRUCTIONS, MEMORY_ISOLATED)
             VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $code,
            mb_substr($name, 0, 190, 'UTF-8'),
            json_encode($aliases, JSON_UNESCAPED_UNICODE),
            trim((string)($data['description'] ?? '')),
            $status,
            $managerId,
            $startDate,
            $plannedEnd,
            $actualEnd,
            $actorUserId,
            $now,
            $now,
            $owner,
            self::clipInstructions($data['instructions'] ?? ''),
            !empty($data['memory_isolated']) ? 1 : 0,
        ]);
        $id = (int)Database::pdo()->lastInsertId();

        if ($managerId > 0) {
            ProjectMembersRepository::saveMember($id, $managerId, 0, 'manager', $actorUserId);
        }

        if ($owner === 0) {
            EventBus::emit('projects.created', ['project_id' => $id, 'actor_user_id' => $actorUserId]);
        }
        return $id;
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function update(int $id, array $data, int $actorUserId): void
    {
        $cur = self::find($id);
        if ($cur === null) {
            throw new RuntimeException(t('projects.err.not_found'));
        }
        if (self::isPersonal($cur)) {
            unset($data['code'], $data['manager_user_id']);
        }

        $name = array_key_exists('name', $data) ? trim((string)$data['name']) : (string)$cur['NAME'];
        if ($name === '') {
            throw new InvalidArgumentException(t('projects.err.name_required'));
        }

        $code = array_key_exists('code', $data) && trim((string)$data['code']) !== ''
            ? self::normalizeCode((string)$data['code'], $name)
            : (string)$cur['CODE'];
        if ($code !== (string)$cur['CODE']) {
            $existing = self::findByCode($code);
            if ($existing !== null && (int)$existing['ID'] !== $id) {
                throw new InvalidArgumentException(t('projects.err.code_taken'));
            }
        }

        $aliases = array_key_exists('aliases', $data) ? self::parseAliases($data['aliases']) : $cur['aliases'];
        $description = array_key_exists('description', $data) ? trim((string)$data['description']) : (string)($cur['DESCRIPTION'] ?? '');
        $oldStatus = (string)$cur['STATUS'];
        $oldManagerId = (int)$cur['MANAGER_USER_ID'];
        $status = array_key_exists('status', $data) ? self::normalizeStatus((string)$data['status']) : $oldStatus;
        $managerId = array_key_exists('manager_user_id', $data) ? max(0, (int)$data['manager_user_id']) : $oldManagerId;
        $startDate = array_key_exists('start_date', $data) ? self::normalizeDate($data['start_date']) : ($cur['START_DATE'] ?? null);
        $plannedEnd = array_key_exists('planned_end_date', $data) ? self::normalizeDate($data['planned_end_date']) : ($cur['PLANNED_END_DATE'] ?? null);
        $actualEnd = array_key_exists('actual_end_date', $data) ? self::normalizeDate($data['actual_end_date']) : ($cur['ACTUAL_END_DATE'] ?? null);
        $now = gmdate('Y-m-d H:i:s');

        $stmt = Database::pdo()->prepare(
            'UPDATE base_projects
             SET CODE = ?, NAME = ?, ALIASES_JSON = ?, DESCRIPTION = ?, STATUS = ?, MANAGER_USER_ID = ?,
                 START_DATE = ?, PLANNED_END_DATE = ?, ACTUAL_END_DATE = ?, UPDATED_AT = ?, INSTRUCTIONS = ?, MEMORY_ISOLATED = ?
             WHERE ID = ?'
        );
        $stmt->execute([
            $code,
            mb_substr($name, 0, 190, 'UTF-8'),
            json_encode($aliases, JSON_UNESCAPED_UNICODE),
            $description,
            $status,
            $managerId,
            $startDate,
            $plannedEnd,
            $actualEnd,
            $now,
            array_key_exists('instructions', $data) ? self::clipInstructions($data['instructions']) : (string)($cur['INSTRUCTIONS'] ?? ''),
            (array_key_exists('memory_isolated', $data) ? !empty($data['memory_isolated']) : !empty($cur['MEMORY_ISOLATED'])) ? 1 : 0,
            $id,
        ]);

        if ($oldManagerId > 0 && $oldManagerId !== $managerId) {
            ProjectMembersRepository::demoteManagerToMember($id, $oldManagerId);
        }
        if ($managerId > 0) {
            ProjectMembersRepository::saveMember($id, $managerId, 0, 'manager', $actorUserId);
        }

        if (self::isPersonal($cur)) {
            return; // the shared activity journal must not mention it
        }

        EventBus::emit('projects.updated', ['project_id' => $id, 'actor_user_id' => $actorUserId]);
        if ($status !== $oldStatus) {
            EventBus::emit('projects.status_changed', [
                'project_id' => $id,
                'old_status' => $oldStatus,
                'new_status' => $status,
                'actor_user_id' => $actorUserId,
            ]);
        }
    }

    /** Personal project of an import source: one per owner and external id, a name edited by the owner is kept. */
    public static function personalByExternalId(int $ownerId, string $externalId, string $name): int
    {
        $code = 'p' . $ownerId . '-' . substr(sha1($externalId), 0, 32);
        $row = self::findByCode($code);
        if ($row !== null) {
            return (int)$row['ID'];
        }
        $id = self::create(['name' => $name, 'personal' => true], $ownerId);
        Database::pdo()->prepare('UPDATE base_projects SET CODE = ? WHERE ID = ? AND OWNER_USER_ID = ?')->execute([$code, $id, $ownerId]);

        return $id;
    }

    /** Hard delete, personal projects only (shared ones are archived). */
    public static function deletePersonal(int $id, int $ownerId): void
    {
        $p = self::find($id);
        if ($p === null || !self::isPersonal($p) || (int)$p['OWNER_USER_ID'] !== $ownerId) {
            throw new InvalidArgumentException(t('projects.err.not_found'));
        }
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_project_links WHERE PROJECT_ID = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM base_project_members WHERE PROJECT_ID = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM base_projects WHERE ID = ? AND OWNER_USER_ID = ?')->execute([$id, $ownerId]);
    }

    private static function clipInstructions($raw): string
    {
        return mb_substr(trim((string)$raw), 0, 8000, 'UTF-8');
    }

    public static function archive(int $id, int $actorUserId): void
    {
        self::update($id, ['status' => 'archived'], $actorUserId);
    }

    /**
     * Compact JSON representation for MCP / AgentHttp.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function toCompactJson(array $row): array
    {
        $desc = trim((string)($row['DESCRIPTION'] ?? ''));
        return [
            'id' => (int)$row['ID'],
            'code' => (string)$row['CODE'],
            'name' => (string)$row['NAME'],
            'aliases' => $row['aliases'] ?? [],
            'short_description' => mb_strlen($desc, 'UTF-8') > 160 ? mb_substr($desc, 0, 157, 'UTF-8') . '...' : $desc,
            'status' => (string)$row['STATUS'],
            'personal' => self::isPersonal($row),
            'manager_user_id' => (int)($row['MANAGER_USER_ID'] ?? 0),
            'start_date' => $row['START_DATE'] ?? null,
            'planned_end_date' => $row['PLANNED_END_DATE'] ?? null,
            'actual_end_date' => $row['ACTUAL_END_DATE'] ?? null,
        ];
    }

    /**
     * @param mixed $val
     */
    private static function normalizeDate($val): ?string
    {
        $s = trim((string)$val);
        if ($s === '') {
            return null;
        }
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1 ? $s : null;
    }
}
