<?php
declare(strict_types=1);

final class TimetrackRepository
{
    public const MEASUREMENT_METHODS = ['exact', 'estimated', 'manual', 'incomplete'];

    /**
     * @param mixed $raw
     */
    public static function normalizeMeasurementMethod($raw, string $default = 'manual'): string
    {
        $m = strtolower(trim((string)$raw));
        return in_array($m, self::MEASUREMENT_METHODS, true) ? $m : $default;
    }

    public static function formatHours(int $seconds): string
    {
        return number_format($seconds / 3600, 2, '.', '');
    }

    /**
     * Build SQL visibility filter for entries/chats based on viewer permissions.
     *
     * @return array{sql:string, params:list<mixed>}
     */
    public static function visibilityWhere(string $alias, int $viewerId, string $projectCol = 'PROJECT_ID'): array
    {
        if (Auth::can('timetrack.view_all')) {
            return ['sql' => '1=1', 'params' => []];
        }
        if (Auth::can('timetrack.view_project')) {
            return [
                'sql' => "({$alias}.USER_ID = ? OR {$alias}.{$projectCol} IN (
                    SELECT p.ID FROM base_projects p
                    WHERE p.MANAGER_USER_ID = ? OR p.CREATED_BY = ?
                       OR EXISTS (SELECT 1 FROM base_project_members pm WHERE pm.PROJECT_ID = p.ID AND pm.USER_ID = ? AND pm.STATUS = 'active')
                ))",
                'params' => [$viewerId, $viewerId, $viewerId, $viewerId],
            ];
        }
        return ['sql' => "{$alias}.USER_ID = ?", 'params' => [$viewerId]];
    }

    /**
     * User ids that have non-excluded entries visible to the viewer (for the user filter selector).
     *
     * @return list<int>
     */
    public static function visibleUserIds(int $viewerId): array
    {
        $vis = self::visibilityWhere('e', $viewerId);
        $stmt = Database::pdo()->prepare(
            "SELECT DISTINCT e.USER_ID FROM base_timetrack_entries e WHERE e.IS_EXCLUDED = 0 AND {$vis['sql']}"
        );
        $stmt->execute($vis['params']);
        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }

    /**
     * Project ids with non-excluded entries visible to the viewer (project filter for summary and entries).
     * Ignores the other list filters; unassigned (0) is not an option.
     *
     * @return list<int>
     */
    public static function visibleEntryProjectIds(int $viewerId): array
    {
        $vis = self::visibilityWhere('e', $viewerId);
        $stmt = Database::pdo()->prepare(
            "SELECT DISTINCT e.PROJECT_ID FROM base_timetrack_entries e WHERE e.IS_EXCLUDED = 0 AND e.PROJECT_ID > 0 AND {$vis['sql']}"
        );
        $stmt->execute($vis['params']);
        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }

    /**
     * Current project ids of chats visible to the viewer (project filter for the chats list).
     * Ignores the other list filters; unassigned (0) is not an option.
     *
     * @return list<int>
     */
    public static function visibleChatProjectIds(int $viewerId): array
    {
        $vis = self::visibilityWhere('c', $viewerId, 'CURRENT_PROJECT_ID');
        $stmt = Database::pdo()->prepare(
            "SELECT DISTINCT c.CURRENT_PROJECT_ID FROM base_timetrack_chats c WHERE c.CURRENT_PROJECT_ID > 0 AND {$vis['sql']}"
        );
        $stmt->execute($vis['params']);
        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }

    /**
     * Per-project totals (human/agent/subagent seconds) for a list of project ids.
     *
     * @param list<int> $projectIds
     * @return array<int,array{human_sec:int,agent_sec:int,subagent_sec:int}>
     */
    public static function totalsByProjects(array $projectIds, int $viewerId, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $ids = [];
        foreach ($projectIds as $pid) {
            $pid = (int)$pid;
            if ($pid > 0) {
                $ids[$pid] = $pid;
            }
        }
        if ($ids === []) {
            return [];
        }
        $vis = self::visibilityWhere('e', $viewerId);
        $where = ['e.IS_EXCLUDED = 0', 'e.PROJECT_ID IN (' . implode(',', $ids) . ')', $vis['sql']];
        $params = $vis['params'];
        if ($dateFrom !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1) {
            $where[] = 'COALESCE(e.STARTED_TS, e.CREATED_AT) >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1) {
            $where[] = 'COALESCE(e.STARTED_TS, e.CREATED_AT) <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }
        $stmt = Database::pdo()->prepare(
            "SELECT e.PROJECT_ID,
                    SUM(CASE WHEN e.ACTOR_KIND = 'human' THEN e.DURATION_SEC ELSE 0 END) AS HUMAN_SEC,
                    SUM(CASE WHEN e.ACTOR_KIND = 'agent' THEN e.DURATION_SEC ELSE 0 END) AS AGENT_SEC,
                    SUM(CASE WHEN e.ACTOR_KIND = 'subagent' THEN e.DURATION_SEC ELSE 0 END) AS SUBAGENT_SEC
             FROM base_timetrack_entries e
             WHERE " . implode(' AND ', $where) . "
             GROUP BY e.PROJECT_ID"
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int)$r['PROJECT_ID']] = [
                'human_sec' => (int)$r['HUMAN_SEC'],
                'agent_sec' => (int)$r['AGENT_SEC'],
                'subagent_sec' => (int)$r['SUBAGENT_SEC'],
            ];
        }
        return $out;
    }

    /**
     * Non-excluded entries of the given projects that start inside [fromUtc, toUtc).
     * Timestamps are UTC, DB format (Y-m-d H:i:s). Used for per-day charts; bucketing is done by the caller.
     *
     * @param list<int> $projectIds
     * @return list<array{TS:string,ACTOR_KIND:string,DURATION_SEC:int|string}>
     */
    public static function entriesInRange(array $projectIds, int $viewerId, string $fromUtc, string $toUtc): array
    {
        $ids = [];
        foreach ($projectIds as $pid) {
            $pid = (int)$pid;
            if ($pid > 0) {
                $ids[$pid] = $pid;
            }
        }
        if ($ids === []) {
            return [];
        }
        $vis = self::visibilityWhere('e', $viewerId);
        $stmt = Database::pdo()->prepare(
            "SELECT COALESCE(e.STARTED_TS, e.CREATED_AT) AS TS, e.ACTOR_KIND, e.DURATION_SEC
             FROM base_timetrack_entries e
             WHERE e.IS_EXCLUDED = 0
               AND e.PROJECT_ID IN (" . implode(',', $ids) . ")
               AND {$vis['sql']}
               AND COALESCE(e.STARTED_TS, e.CREATED_AT) >= ?
               AND COALESCE(e.STARTED_TS, e.CREATED_AT) < ?"
        );
        $stmt->execute(array_merge($vis['params'], [$fromUtc, $toUtc]));
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string,mixed> $filters
     * @return array{totals:array<string,mixed>, groups:list<array<string,mixed>>}
     */
    public static function summary(array $filters, int $viewerId): array
    {
        $pdo = Database::pdo();
        $vis = self::visibilityWhere('e', $viewerId);
        $where = ['e.IS_EXCLUDED = 0', $vis['sql']];
        $params = $vis['params'];

        $dateFrom = trim((string)($filters['date_from'] ?? ''));
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1) {
            $where[] = 'COALESCE(e.STARTED_TS, e.CREATED_AT) >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }
        $dateTo = trim((string)($filters['date_to'] ?? ''));
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1) {
            $where[] = 'COALESCE(e.STARTED_TS, e.CREATED_AT) <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }
        $projectId = (int)($filters['project_id'] ?? 0);
        if ($projectId > 0) {
            $where[] = 'e.PROJECT_ID = ?';
            $params[] = $projectId;
        }
        $userId = (int)($filters['user_id'] ?? 0);
        if ($userId > 0) {
            $where[] = 'e.USER_ID = ?';
            $params[] = $userId;
        }
        $source = trim((string)($filters['source'] ?? ''));
        if ($source !== '') {
            $where[] = 'e.SOURCE = ?';
            $params[] = $source;
        }
        $activity = trim((string)($filters['activity_kind'] ?? ''));
        if ($activity !== '') {
            $where[] = 'e.ACTIVITY_KIND = ?';
            $params[] = $activity;
        }

        $groupBy = (string)($filters['group_by'] ?? 'project_user');
        if (!in_array($groupBy, ['project_user', 'user_project', 'project_chat', 'date_project'], true)) {
            $groupBy = 'project_user';
        }

        if ($groupBy === 'user_project') {
            $gCols = 'e.USER_ID AS G1, e.PROJECT_ID AS G2';
        } elseif ($groupBy === 'project_chat') {
            $gCols = 'e.PROJECT_ID AS G1, e.CHAT_ID AS G2';
        } elseif ($groupBy === 'date_project') {
            $gCols = 'DATE(COALESCE(e.STARTED_TS, e.CREATED_AT)) AS G1, e.PROJECT_ID AS G2';
        } else {
            $gCols = 'e.PROJECT_ID AS G1, e.USER_ID AS G2';
        }

        $sql = "SELECT {$gCols},
                    SUM(CASE WHEN e.ACTOR_KIND = 'human' THEN e.DURATION_SEC ELSE 0 END) AS HUMAN_SEC,
                    SUM(CASE WHEN e.ACTOR_KIND = 'agent' THEN e.DURATION_SEC ELSE 0 END) AS AGENT_SEC,
                    SUM(CASE WHEN e.ACTOR_KIND = 'subagent' THEN e.DURATION_SEC ELSE 0 END) AS SUBAGENT_SEC,
                    SUM(CASE WHEN e.ACTOR_KIND = 'human' AND e.MEASUREMENT_METHOD = 'estimated' THEN e.DURATION_SEC ELSE 0 END) AS ESTIMATED_HUMAN_SEC,
                    COUNT(*) AS ENTRIES_COUNT
                FROM base_timetrack_entries e
                WHERE " . implode(' AND ', $where) . "
                GROUP BY G1, G2
                ORDER BY HUMAN_SEC DESC, AGENT_SEC DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $totals = ['human_sec' => 0, 'agent_sec' => 0, 'subagent_sec' => 0, 'estimated_human_sec' => 0, 'entries_count' => 0];
        $groups = [];
        foreach ($rows as $r) {
            $h = (int)$r['HUMAN_SEC'];
            $a = (int)$r['AGENT_SEC'];
            $s = (int)$r['SUBAGENT_SEC'];
            $eh = (int)$r['ESTIMATED_HUMAN_SEC'];
            $cnt = (int)$r['ENTRIES_COUNT'];
            $totals['human_sec'] += $h;
            $totals['agent_sec'] += $a;
            $totals['subagent_sec'] += $s;
            $totals['estimated_human_sec'] += $eh;
            $totals['entries_count'] += $cnt;
            $groups[] = [
                'g1' => $r['G1'],
                'g2' => $r['G2'],
                'human_sec' => $h,
                'agent_sec' => $a,
                'subagent_sec' => $s,
                'estimated_human_sec' => $eh,
                'estimated_share' => $h > 0 ? round(($eh / $h) * 100, 1) : 0.0,
                'entries_count' => $cnt,
            ];
        }
        $totals['estimated_share'] = $totals['human_sec'] > 0
            ? round(($totals['estimated_human_sec'] / $totals['human_sec']) * 100, 1)
            : 0.0;

        return ['totals' => $totals, 'groups' => $groups];
    }

    /**
     * @param array<string,mixed> $filters
     * @return array{rows:list<array<string,mixed>>, total:int}
     */
    public static function listEntries(array $filters, int $viewerId): array
    {
        $pdo = Database::pdo();
        $vis = self::visibilityWhere('e', $viewerId);
        $where = [$vis['sql']];
        $params = $vis['params'];

        if (empty($filters['include_excluded'])) {
            $where[] = 'e.IS_EXCLUDED = 0';
        }
        $dateFrom = trim((string)($filters['date_from'] ?? ''));
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1) {
            $where[] = 'COALESCE(e.STARTED_TS, e.CREATED_AT) >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }
        $dateTo = trim((string)($filters['date_to'] ?? ''));
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1) {
            $where[] = 'COALESCE(e.STARTED_TS, e.CREATED_AT) <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }
        if ((int)($filters['project_id'] ?? 0) > 0) {
            $where[] = 'e.PROJECT_ID = ?';
            $params[] = (int)$filters['project_id'];
        }
        if ((int)($filters['user_id'] ?? 0) > 0) {
            $where[] = 'e.USER_ID = ?';
            $params[] = (int)$filters['user_id'];
        }
        if (trim((string)($filters['source'] ?? '')) !== '') {
            $where[] = 'e.SOURCE = ?';
            $params[] = trim((string)$filters['source']);
        }
        if (trim((string)($filters['actor_kind'] ?? '')) !== '') {
            $where[] = 'e.ACTOR_KIND = ?';
            $params[] = trim((string)$filters['actor_kind']);
        }

        $whereSql = implode(' AND ', $where);
        $cStmt = $pdo->prepare('SELECT COUNT(*) FROM base_timetrack_entries e WHERE ' . $whereSql);
        $cStmt->execute($params);
        $total = (int)$cStmt->fetchColumn();

        $limit = max(1, min(200, (int)($filters['limit'] ?? 50)));
        $offset = max(0, (int)($filters['offset'] ?? 0));
        $stmt = $pdo->prepare(
            'SELECT e.* FROM base_timetrack_entries e WHERE ' . $whereSql .
            ' ORDER BY COALESCE(e.STARTED_TS, e.CREATED_AT) DESC, e.ID DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute($params);
        return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function findEntry(int $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM base_timetrack_entries WHERE ID = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Create or upsert (by idempotency_key or context_key) a manual/MCP time entry.
     *
     * @param array<string,mixed> $data
     */
    public static function createOrUpsertEntry(array $data, int $actorUserId, string $regMethod = 'manual'): int
    {
        $pdo = Database::pdo();
        $userId = (int)($data['user_id'] ?? $actorUserId);
        if ($userId <= 0 || ($userId !== $actorUserId && !Auth::can('timetrack.edit_others'))) {
            $userId = $actorUserId;
        }
        $projectId = max(0, (int)($data['project_id'] ?? 0));
        $source = substr(trim((string)($data['source'] ?? ($regMethod === 'mcp' ? 'chatgpt' : 'manual'))), 0, 32);
        $actorKind = strtolower(trim((string)($data['actor_kind'] ?? 'human')));
        if (!in_array($actorKind, ['human', 'agent', 'subagent'], true)) {
            $actorKind = 'human';
        }
        $activity = substr(trim((string)($data['activity_kind'] ?? 'work')), 0, 48);
        $measurementMethod = self::normalizeMeasurementMethod($data['measurement_method'] ?? null, 'manual');
        $hasMeasurementParam = array_key_exists('measurement_method', $data) && trim((string)$data['measurement_method']) !== '';
        $started = self::normalizeDatetime($data['started_ts'] ?? null);
        $ended = self::normalizeDatetime($data['ended_ts'] ?? null);

        $durSec = 0;
        if (isset($data['duration_sec']) && (int)$data['duration_sec'] > 0) {
            $durSec = (int)$data['duration_sec'];
        } elseif (isset($data['duration_min']) && (float)$data['duration_min'] > 0) {
            $durSec = (int)round((float)$data['duration_min'] * 60);
        } elseif ($started !== null && $ended !== null) {
            $s = strtotime($started . ' UTC');
            $e = strtotime($ended . ' UTC');
            if ($s !== false && $e !== false && $e > $s) {
                $durSec = $e - $s;
            }
        }
        if ($durSec <= 0) {
            throw new InvalidArgumentException(t('timetrack.err.duration_required'));
        }

        $title = mb_substr(trim((string)($data['title'] ?? '')), 0, 255, 'UTF-8');
        $note = trim((string)($data['note'] ?? ''));
        $contextKey = substr(trim((string)($data['context_key'] ?? '')), 0, 160);
        $idemKey = substr(trim((string)($data['idempotency_key'] ?? '')), 0, 128);
        $now = gmdate('Y-m-d H:i:s');

        if ($idemKey !== '') {
            $st = $pdo->prepare('SELECT ID FROM base_timetrack_entries WHERE USER_ID = ? AND IDEMPOTENCY_KEY = ? LIMIT 1');
            $st->execute([$userId, $idemKey]);
            $existingId = (int)$st->fetchColumn();
            if ($existingId > 0) {
                return $existingId;
            }
        }

        if ($contextKey !== '') {
            $st = $pdo->prepare('SELECT ID FROM base_timetrack_entries WHERE USER_ID = ? AND CONTEXT_KEY = ? LIMIT 1');
            $st->execute([$userId, $contextKey]);
            $existingId = (int)$st->fetchColumn();
            if ($existingId > 0) {
                $pdo->prepare(
                    'UPDATE base_timetrack_entries
                     SET PROJECT_ID = ?, DURATION_SEC = ?, STARTED_TS = COALESCE(?, STARTED_TS), ENDED_TS = COALESCE(?, ENDED_TS),
                         MEASUREMENT_METHOD = CASE WHEN ? = 1 THEN ? ELSE MEASUREMENT_METHOD END,
                         TITLE = CASE WHEN ? <> \'\' THEN ? ELSE TITLE END, NOTE = ?, UPDATED_AT = ?
                     WHERE ID = ?'
                )->execute([$projectId, $durSec, $started, $ended, $hasMeasurementParam ? 1 : 0, $measurementMethod, $title, $title, $note, $now, $existingId]);
                return $existingId;
            }
        }

        $stmt = $pdo->prepare(
            "INSERT INTO base_timetrack_entries
             (USER_ID, PROJECT_ID, CHAT_ID, SOURCE, REG_METHOD, ACTOR_KIND, ACTIVITY_KIND, MEASUREMENT_METHOD,
              STARTED_TS, ENDED_TS, DURATION_SEC, TITLE, NOTE, CONTEXT_KEY, IDEMPOTENCY_KEY, SOURCE_EVENT_IDS_JSON,
              IS_MANUAL_OVERRIDE, IS_EXCLUDED, NEEDS_REVIEW, REVIEW_REASON, CREATED_BY, CREATED_AT, UPDATED_AT)
             VALUES (?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '[]', 1, 0, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $userId,
            $projectId,
            $source,
            $regMethod,
            $actorKind,
            $activity,
            $measurementMethod,
            $started ?? $now,
            $ended,
            $durSec,
            $title,
            $note,
            $contextKey,
            $idemKey,
            $projectId === 0 ? 1 : 0,
            $projectId === 0 ? 'unassigned' : '',
            $actorUserId,
            $now,
            $now,
        ]);
        return (int)$pdo->lastInsertId();
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function updateEntry(int $id, array $data): void
    {
        $cur = self::findEntry($id);
        if ($cur === null) {
            throw new RuntimeException(t('timetrack.err.not_found'));
        }
        $projectId = array_key_exists('project_id', $data) ? max(0, (int)$data['project_id']) : (int)$cur['PROJECT_ID'];
        $durSec = (int)$cur['DURATION_SEC'];
        if (isset($data['duration_sec']) && (int)$data['duration_sec'] > 0) {
            $durSec = (int)$data['duration_sec'];
        } elseif (isset($data['duration_min']) && (float)$data['duration_min'] > 0) {
            $durSec = (int)round((float)$data['duration_min'] * 60);
        }
        $title = array_key_exists('title', $data) ? mb_substr(trim((string)$data['title']), 0, 255, 'UTF-8') : (string)$cur['TITLE'];
        $note = array_key_exists('note', $data) ? trim((string)$data['note']) : (string)($cur['NOTE'] ?? '');
        $activity = array_key_exists('activity_kind', $data) ? substr(trim((string)$data['activity_kind']), 0, 48) : (string)$cur['ACTIVITY_KIND'];
        $measurementMethod = array_key_exists('measurement_method', $data)
            ? self::normalizeMeasurementMethod($data['measurement_method'], (string)$cur['MEASUREMENT_METHOD'])
            : (string)$cur['MEASUREMENT_METHOD'];
        $now = gmdate('Y-m-d H:i:s');

        Database::pdo()->prepare(
            "UPDATE base_timetrack_entries
             SET PROJECT_ID = ?, DURATION_SEC = ?, TITLE = ?, NOTE = ?, ACTIVITY_KIND = ?, MEASUREMENT_METHOD = ?,
                 IS_MANUAL_OVERRIDE = 1, NEEDS_REVIEW = ?, REVIEW_REASON = ?, UPDATED_AT = ?
             WHERE ID = ?"
        )->execute([
            $projectId,
            $durSec,
            $title,
            $note,
            $activity,
            $measurementMethod,
            $projectId === 0 ? 1 : 0,
            $projectId === 0 ? 'unassigned' : '',
            $now,
            $id,
        ]);
    }

    public static function setEntryExcluded(int $id, bool $excluded): void
    {
        Database::pdo()->prepare('UPDATE base_timetrack_entries SET IS_EXCLUDED = ?, IS_MANUAL_OVERRIDE = 1, UPDATED_AT = ? WHERE ID = ?')
            ->execute([$excluded ? 1 : 0, gmdate('Y-m-d H:i:s'), $id]);
    }

    public static function deleteEntry(int $id): void
    {
        Database::pdo()->prepare('DELETE FROM base_timetrack_entries WHERE ID = ?')->execute([$id]);
    }

    /**
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    public static function listChats(array $filters, int $viewerId): array
    {
        $pdo = Database::pdo();
        $vis = self::visibilityWhere('c', $viewerId, 'CURRENT_PROJECT_ID');
        $where = [$vis['sql']];
        $params = $vis['params'];

        if (!empty($filters['inbox_only'])) {
            $where[] = '(c.CURRENT_PROJECT_ID = 0 OR c.NEEDS_REVIEW = 1) AND c.EXCLUDED = 0';
        }
        if ((int)($filters['project_id'] ?? 0) > 0) {
            $where[] = 'c.CURRENT_PROJECT_ID = ?';
            $params[] = (int)$filters['project_id'];
        }
        if ((int)($filters['user_id'] ?? 0) > 0) {
            $where[] = 'c.USER_ID = ?';
            $params[] = (int)$filters['user_id'];
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(c.CURRENT_TITLE LIKE ? OR c.WORKSPACE_PATH LIKE ? OR c.EXTERNAL_CHAT_ID LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $maxLimit = !empty($filters['inbox_only']) ? 1000 : 200;
        $limit = max(1, min($maxLimit, (int)($filters['limit'] ?? 50)));
        $offset = max(0, (int)($filters['offset'] ?? 0));
        $sql = 'SELECT c.* FROM base_timetrack_chats c WHERE ' . implode(' AND ', $where) .
            ' ORDER BY c.LAST_EVENT_AT DESC, c.ID DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function findChat(int $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM base_timetrack_chats WHERE ID = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function setChatExcluded(int $chatId, bool $excluded): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $flag = $excluded ? 1 : 0;
        Database::pdo()->prepare('UPDATE base_timetrack_chats SET EXCLUDED = ?, NEEDS_REVIEW = 0, UPDATED_AT = ? WHERE ID = ?')
            ->execute([$flag, $now, $chatId]);
        Database::pdo()->prepare('UPDATE base_timetrack_entries SET IS_EXCLUDED = ?, UPDATED_AT = ? WHERE CHAT_ID = ? AND IS_MANUAL_OVERRIDE = 0')
            ->execute([$flag, $now, $chatId]);
    }

    public static function pruneOldRawEvents(): int
    {
        $days = TimetrackConfig::rawRetentionDays();
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $stmt = Database::pdo()->prepare('DELETE FROM base_timetrack_raw_events WHERE PROCESSED = 1 AND RECEIVED_TS < ?');
        $stmt->execute([$cutoff]);
        return $stmt->rowCount();
    }

    /**
     * @param mixed $val
     */
    private static function normalizeDatetime($val): ?string
    {
        $s = trim((string)$val);
        if ($s === '') {
            return null;
        }
        $ts = strtotime($s);
        return $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : null;
    }
}
