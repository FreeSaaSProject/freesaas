<?php
declare(strict_types=1);

/**
 * Long-term memory of one employee (base_ai_emp_memories + links).
 * Every query is scoped by the employee id resolved from the token: there is no way to address another employee.
 */
final class AiEmpMemory
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_ai_emp_memories');
    }

    /**
     * @param array<string,mixed> $data
     * @return array{id:int}
     */
    public static function create(int $employeeId, array $data, int $actorUserId, string $source): array
    {
        if (class_exists(AiEmpQaContext::class, false) && AiEmpQaContext::blocksSideEffects($employeeId)) {
            AiEmpQaContext::noteBlocked('memory_write');
            AiEmpQaContext::noteDryRun('memory_write', [
                'ok' => true,
                'dry_run' => true,
                'qa' => true,
                'message' => 'qa_memory_write_blocked',
            ]);
            throw new AiEmpException('qa_memory_forbidden', 403);
        }
        $title = AiEmpSupport::str($data['title'] ?? '', 255);
        $body = AiEmpSupport::str($data['body_md'] ?? '', 0);
        if ($title === '' && $body === '') {
            throw new AiEmpException('memory_empty', 400);
        }
        $tags = AiEmpSupport::tags($data['tags'] ?? []);
        AiEmpSecretGuard::assertClean([$title, $body, implode(' ', $tags)]);
        $type = AiEmpSupport::str($data['memory_type'] ?? 'observation', 64);
        if (!in_array($type, AiEmpSupport::MEMORY_TYPES, true)) {
            $type = 'observation';
        }
        $confidence = AiEmpSupport::str($data['confidence'] ?? 'plausible', 16);
        if (!in_array($confidence, AiEmpSupport::CONFIDENCE, true)) {
            $confidence = 'plausible';
        }
        // Agents cannot create canonical facts: canonical is set by the manager only.
        if ($source === AiEmpSupport::SOURCE_AGENT && $confidence === 'canonical') {
            $confidence = 'confirmed';
        }
        $now = AiEmpSupport::now();
        Database::pdo()->prepare(
            'INSERT INTO base_ai_emp_memories
             (EMPLOYEE_ID, TITLE, BODY_MD, MEMORY_TYPE, TAGS_JSON, TAGS_TEXT, IMPORTANCE, SOURCE_REF, CONFIDENCE,
              STATUS, IS_LOCKED, VERSION, LAST_USED_AT, CREATED_AT, UPDATED_AT)
             VALUES (?,?,?,?,?,?,?,?,?,?,0,1,0,?,?)'
        )->execute([
            $employeeId,
            $title,
            $body,
            $type,
            AiEmpSupport::json($tags),
            AiEmpSupport::tagsText($tags),
            AiEmpSupport::int($data['importance'] ?? 50, 1, 100, 50),
            AiEmpSupport::str($data['source_ref'] ?? '', 255),
            $confidence,
            'active',
            $now,
            $now,
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        foreach ((array)($data['links'] ?? []) as $link) {
            self::addLink($id, (string)($link['target_type'] ?? 'custom'), (int)($link['target_id'] ?? 0));
        }
        AiEmpRevisions::record($employeeId, 'memory', $id, 1, $body, ['title' => $title, 'type' => $type], $actorUserId, $source, 'create');
        return ['id' => $id];
    }

    public static function addLink(int $memoryId, string $targetType, int $targetId): void
    {
        if (!in_array($targetType, AiEmpSupport::LINK_TARGETS, true) || $targetId < 0) {
            return;
        }
        Database::pdo()->prepare(
            'INSERT IGNORE INTO base_ai_emp_memory_links (MEMORY_ID, TARGET_TYPE, TARGET_ID) VALUES (?,?,?)'
        )->execute([$memoryId, $targetType, $targetId]);
    }

    /** @return array<string,mixed>|null own memory only */
    public static function find(int $employeeId, int $id, bool $touch = true): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_ai_emp_memories WHERE ID = ? AND EMPLOYEE_ID = ? LIMIT 1');
        $st->execute([$id, $employeeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if ($touch) {
            Database::pdo()->prepare('UPDATE base_ai_emp_memories SET LAST_USED_AT = ? WHERE ID = ?')
                ->execute([AiEmpSupport::now(), $id]);
        }
        $row['links'] = self::linksOf($id);
        return $row;
    }

    /** @return list<array{target_type:string,target_id:int}> */
    public static function linksOf(int $memoryId): array
    {
        $st = Database::pdo()->prepare('SELECT TARGET_TYPE, TARGET_ID FROM base_ai_emp_memory_links WHERE MEMORY_ID = ?');
        $st->execute([$memoryId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[] = ['target_type' => (string)$r['TARGET_TYPE'], 'target_id' => (int)$r['TARGET_ID']];
        }
        return $out;
    }

    /**
     * Update own memory. Locked records (IS_LOCKED=1) cannot be changed by agents.
     *
     * @param array<string,mixed> $data
     */
    public static function update(int $employeeId, int $id, array $data, int $actorUserId, string $source): void
    {
        $row = self::find($employeeId, $id, false);
        if ($row === null) {
            throw new AiEmpException('memory_not_found', 404);
        }
        if ((int)$row['IS_LOCKED'] === 1 && $source === AiEmpSupport::SOURCE_AGENT) {
            throw new AiEmpException('memory_locked', 423);
        }
        $title = array_key_exists('title', $data) ? AiEmpSupport::str($data['title'], 255) : (string)$row['TITLE'];
        $body = array_key_exists('body_md', $data) ? AiEmpSupport::str($data['body_md'], 0) : (string)($row['BODY_MD'] ?? '');
        $tags = array_key_exists('tags', $data) ? AiEmpSupport::tags($data['tags']) : AiEmpSupport::decode((string)($row['TAGS_JSON'] ?? ''));
        AiEmpSecretGuard::assertClean([$title, $body, implode(' ', $tags)]);
        $sets = ['TITLE = ?', 'BODY_MD = ?', 'TAGS_JSON = ?', 'TAGS_TEXT = ?', 'VERSION = VERSION + 1', 'UPDATED_AT = ?'];
        $params = [$title, $body, AiEmpSupport::json($tags), AiEmpSupport::tagsText($tags), AiEmpSupport::now()];
        if (array_key_exists('importance', $data)) {
            $sets[] = 'IMPORTANCE = ?';
            $params[] = AiEmpSupport::int($data['importance'], 1, 100, 50);
        }
        if (array_key_exists('memory_type', $data)) {
            $type = AiEmpSupport::str($data['memory_type'], 64);
            if (in_array($type, AiEmpSupport::MEMORY_TYPES, true)) {
                $sets[] = 'MEMORY_TYPE = ?';
                $params[] = $type;
            }
        }
        if (array_key_exists('confidence', $data)) {
            $conf = AiEmpSupport::str($data['confidence'], 16);
            if (in_array($conf, AiEmpSupport::CONFIDENCE, true)
                && !($source === AiEmpSupport::SOURCE_AGENT && $conf === 'canonical')) {
                $sets[] = 'CONFIDENCE = ?';
                $params[] = $conf;
            }
        }
        $params[] = $id;
        $params[] = $employeeId;
        Database::pdo()->prepare('UPDATE base_ai_emp_memories SET ' . implode(', ', $sets) . ' WHERE ID = ? AND EMPLOYEE_ID = ?')
            ->execute($params);
        AiEmpRevisions::record($employeeId, 'memory', $id, (int)$row['VERSION'] + 1, $body,
            ['title' => $title], $actorUserId, $source, 'update');
    }

    /** Manager-only lock toggle: protects critical memories from agent edits and archiving. */
    public static function setLocked(int $employeeId, int $id, bool $locked): void
    {
        $st = Database::pdo()->prepare('UPDATE base_ai_emp_memories SET IS_LOCKED = ? WHERE ID = ? AND EMPLOYEE_ID = ?');
        $st->execute([$locked ? 1 : 0, $id, $employeeId]);
        if ($st->rowCount() === 0 && self::find($employeeId, $id, false) === null) {
            throw new AiEmpException('memory_not_found', 404);
        }
    }

    public static function archive(int $employeeId, int $id, int $actorUserId, string $source): void
    {
        $row = self::find($employeeId, $id, false);
        if ($row === null) {
            throw new AiEmpException('memory_not_found', 404);
        }
        if ((int)$row['IS_LOCKED'] === 1 && $source === AiEmpSupport::SOURCE_AGENT) {
            throw new AiEmpException('memory_locked', 423);
        }
        Database::pdo()->prepare('UPDATE base_ai_emp_memories SET STATUS = ?, UPDATED_AT = ? WHERE ID = ? AND EMPLOYEE_ID = ?')
            ->execute(['archived', AiEmpSupport::now(), $id, $employeeId]);
        AiEmpRevisions::record($employeeId, 'memory', $id, (int)$row['VERSION'], (string)($row['BODY_MD'] ?? ''), [], $actorUserId, $source, 'archive');
    }

    /**
     * Consolidate several own memories into one generalised record. Sources become superseded
     * (kept for history) and their links move to the new record.
     *
     * @param list<int> $ids
     * @param array<string,mixed> $data
     * @return array{id:int}
     */
    public static function merge(int $employeeId, array $ids, array $data, int $actorUserId, string $source): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));
        if (count($ids) < 2) {
            throw new AiEmpException('merge_needs_two', 400);
        }
        $sources = [];
        foreach ($ids as $sid) {
            $row = self::find($employeeId, $sid, false);
            if ($row === null) {
                throw new AiEmpException('memory_not_found', 404);
            }
            if ((int)$row['IS_LOCKED'] === 1 && $source === AiEmpSupport::SOURCE_AGENT) {
                throw new AiEmpException('memory_locked', 423);
            }
            $sources[] = $row;
        }
        $links = [];
        foreach ($sources as $row) {
            foreach ($row['links'] ?? [] as $l) {
                $links[$l['target_type'] . ':' . $l['target_id']] = $l;
            }
        }
        $data['links'] = array_values($links);
        $data['memory_type'] = $data['memory_type'] ?? 'experience_summary';
        $new = self::create($employeeId, $data, $actorUserId, $source);
        $pdo = Database::pdo();
        foreach ($ids as $sid) {
            $pdo->prepare(
                "UPDATE base_ai_emp_memories SET STATUS = 'superseded', SUPERSEDED_BY_ID = ?, UPDATED_AT = ?
                 WHERE ID = ? AND EMPLOYEE_ID = ?"
            )->execute([$new['id'], AiEmpSupport::now(), $sid, $employeeId]);
        }
        AiEmpJournal::add($employeeId, 'memory_consolidated', 'Memory consolidated', implode(',', $ids), '', 0, $actorUserId);
        return $new;
    }

    /**
     * Full-text search over own active memories. Falls back to LIKE for short queries.
     *
     * @param array{q?:string,types?:list<string>,target_type?:string,target_id?:int,limit?:int,include_archived?:bool} $opts
     * @return list<array<string,mixed>>
     */
    public static function search(int $employeeId, array $opts): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $where = ['m.EMPLOYEE_ID = ?'];
        $params = [$employeeId];
        if (empty($opts['include_archived'])) {
            $where[] = "m.STATUS = 'active'";
        }
        $types = array_values(array_filter((array)($opts['types'] ?? []), 'is_string'));
        if ($types !== []) {
            $where[] = 'm.MEMORY_TYPE IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
            foreach ($types as $t) {
                $params[] = $t;
            }
        }
        $join = '';
        $tt = (string)($opts['target_type'] ?? '');
        if ($tt !== '' && in_array($tt, AiEmpSupport::LINK_TARGETS, true)) {
            $join = ' INNER JOIN base_ai_emp_memory_links l ON l.MEMORY_ID = m.ID AND l.TARGET_TYPE = ?';
            array_unshift($params, $tt);
            $tid = (int)($opts['target_id'] ?? 0);
            if ($tid > 0) {
                $where[] = 'l.TARGET_ID = ?';
                $params[] = $tid;
            }
        }
        $q = AiEmpSupport::str($opts['q'] ?? '', 200);
        $order = 'm.IMPORTANCE DESC, m.UPDATED_AT DESC';
        if ($q !== '' && mb_strlen($q, 'UTF-8') >= 3) {
            try {
                $where[] = 'MATCH(m.TITLE, m.BODY_MD, m.TAGS_TEXT) AGAINST (? IN NATURAL LANGUAGE MODE)';
                $params[] = $q;
                $order = 'MATCH(m.TITLE, m.BODY_MD, m.TAGS_TEXT) AGAINST (? IN NATURAL LANGUAGE MODE) DESC, m.IMPORTANCE DESC';
                $orderParams = [$q];
                return self::runSearch($join, $where, $params, $order, $orderParams, (int)($opts['limit'] ?? 20));
            } catch (Throwable $e) {
                // FULLTEXT unavailable (older engine / index missing): fall back to LIKE below.
                array_pop($where);
                array_pop($params);
            }
        }
        if ($q !== '') {
            $where[] = '(m.TITLE LIKE ? OR m.BODY_MD LIKE ? OR m.TAGS_TEXT LIKE ?)';
            $like = '%' . AiEmpSupport::likeEscape($q) . '%';
            array_push($params, $like, $like, $like);
        }
        return self::runSearch($join, $where, $params, $order, [], (int)($opts['limit'] ?? 20));
    }

    /**
     * @param list<string> $where
     * @param list<mixed> $params
     * @param list<mixed> $orderParams
     * @return list<array<string,mixed>>
     */
    private static function runSearch(string $join, array $where, array $params, string $order, array $orderParams, int $limit): array
    {
        $limit = AiEmpSupport::int($limit, 1, 100, 20);
        $st = Database::pdo()->prepare(
            "SELECT m.ID, m.TITLE, m.BODY_MD, m.MEMORY_TYPE, m.TAGS_TEXT, m.IMPORTANCE, m.CONFIDENCE, m.STATUS,
                    m.IS_LOCKED, m.VERSION, m.UPDATED_AT
             FROM base_ai_emp_memories m $join WHERE " . implode(' AND ', $where) . "
             ORDER BY $order LIMIT $limit"
        );
        $st->execute(array_merge($params, $orderParams));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['BODY_MD'] = mb_substr((string)($r['BODY_MD'] ?? ''), 0, 600, 'UTF-8');
        }
        unset($r);
        if ($rows !== []) {
            $ids = array_map(static fn (array $r): int => (int)$r['ID'], $rows);
            Database::pdo()->query('UPDATE base_ai_emp_memories SET LAST_USED_AT = ' . AiEmpSupport::now()
                . ' WHERE ID IN (' . implode(',', $ids) . ')');
        }
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    public static function top(int $employeeId, int $limit = 10): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            "SELECT ID, TITLE, MEMORY_TYPE, IMPORTANCE, CONFIDENCE, IS_LOCKED, UPDATED_AT,
                    LEFT(COALESCE(BODY_MD, ''), 400) AS BODY_MD
             FROM base_ai_emp_memories WHERE EMPLOYEE_ID = ? AND STATUS = 'active'
             ORDER BY IMPORTANCE DESC, UPDATED_AT DESC LIMIT " . AiEmpSupport::int($limit, 1, 50, 10)
        );
        $st->execute([$employeeId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Memories linked to a business object (client, CRM deal, company, ticket, goal). @return list<array<string,mixed>> */
    public static function byEntity(int $employeeId, string $targetType, int $targetId, int $limit = 20): array
    {
        if (!in_array($targetType, AiEmpSupport::LINK_TARGETS, true) || $targetId < 1) {
            throw new AiEmpException('target_invalid', 400);
        }
        $st = Database::pdo()->prepare(
            "SELECT m.ID, m.TITLE, m.MEMORY_TYPE, m.IMPORTANCE, m.CONFIDENCE, m.UPDATED_AT,
                    LEFT(COALESCE(m.BODY_MD, ''), 400) AS BODY_MD
             FROM base_ai_emp_memories m
             INNER JOIN base_ai_emp_memory_links l ON l.MEMORY_ID = m.ID
             WHERE m.EMPLOYEE_ID = ? AND m.STATUS = 'active' AND l.TARGET_TYPE = ? AND l.TARGET_ID = ?
             ORDER BY m.UPDATED_AT DESC LIMIT " . AiEmpSupport::int($limit, 1, 100, 20)
        );
        $st->execute([$employeeId, $targetType, $targetId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Changes since a timestamp (for incremental context). @return list<array<string,mixed>> */
    public static function changes(int $employeeId, int $sinceTs, int $limit = 50): array
    {
        $st = Database::pdo()->prepare(
            "SELECT ID, TITLE, MEMORY_TYPE, STATUS, VERSION, UPDATED_AT FROM base_ai_emp_memories
             WHERE EMPLOYEE_ID = ? AND UPDATED_AT >= ? ORDER BY UPDATED_AT DESC LIMIT " . AiEmpSupport::int($limit, 1, 200, 50)
        );
        $st->execute([$employeeId, max(0, $sinceTs)]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Newest experience summaries (used in brief and recovery context). @return list<array<string,mixed>> */
    public static function experienceSummaries(int $employeeId, int $limit = 3): array
    {
        $st = Database::pdo()->prepare(
            "SELECT ID, TITLE, LEFT(COALESCE(BODY_MD, ''), 1200) AS BODY_MD, UPDATED_AT FROM base_ai_emp_memories
             WHERE EMPLOYEE_ID = ? AND STATUS = 'active' AND MEMORY_TYPE = 'experience_summary'
             ORDER BY UPDATED_AT DESC LIMIT " . AiEmpSupport::int($limit, 1, 10, 3)
        );
        $st->execute([$employeeId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Max UPDATED_AT of active memories (version marker for context deltas). */
    public static function version(int $employeeId): int
    {
        $st = Database::pdo()->prepare("SELECT COALESCE(MAX(UPDATED_AT), 0) FROM base_ai_emp_memories WHERE EMPLOYEE_ID = ?");
        $st->execute([$employeeId]);
        return (int)$st->fetchColumn();
    }
}
