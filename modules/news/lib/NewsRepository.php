<?php
declare(strict_types=1);

final class NewsRepository
{
    public static function typeLabel(int $type): string
    {
        if ($type >= 0 && $type <= 4) {
            return t('core.news.type.' . $type);
        }
        return t('core.news.type_unknown', ['n' => $type]);
    }

    /** Tabs for type switcher — no combined "Все". */
    public static function typeTabs(): array
    {
        return [
            ['id' => 2, 'label' => t('core.news.tab.2'), 'add' => t('core.news.add.2'), 'addType' => 2],
            ['id' => 1, 'label' => t('core.news.tab.1'), 'add' => t('core.news.add.1'), 'addType' => 1],
            ['id' => 3, 'label' => t('core.news.tab.3'), 'add' => t('core.news.add.3'), 'addType' => 3],
            ['id' => 4, 'label' => t('core.news.tab.4'), 'add' => null, 'addType' => null],
        ];
    }

    /** @var array<int, array{NAME:string,COLOR:string,TYPE?:int,DEADLINE_POLICY?:string}>|null */
    private static $statusesCache = null;

    /** @return array<int, array{NAME:string,COLOR:string,TYPE?:int,DEADLINE_POLICY?:string}> */
    public static function statuses(): array
    {
        if (self::$statusesCache !== null) {
            return self::$statusesCache;
        }
        self::$statusesCache = [];
        if (!Database::tableExists('base_news_statuses')) {
            return self::$statusesCache;
        }
        $rows = Database::pdo()->query(
            'SELECT ID, NAME, COLOR, TYPE, DEADLINE_POLICY FROM base_news_statuses ORDER BY ID'
        )->fetchAll();
        foreach ($rows as $r) {
            self::$statusesCache[(int)$r['ID']] = [
                'NAME' => (string)$r['NAME'],
                'COLOR' => (string)$r['COLOR'],
                'TYPE' => (int)($r['TYPE'] ?? 0),
                'DEADLINE_POLICY' => (string)($r['DEADLINE_POLICY'] ?? 'optional'),
            ];
        }
        return self::$statusesCache;
    }

    public static function flushStatusesCache(): void
    {
        self::$statusesCache = null;
    }

    /** @return array<string,string> request sort key => SQL expression */
    public static function listSortMap(int $type = 0): array
    {
        $map = [
            'date' => 'DT',
            'name' => 'NAME',
            'id' => 'ID',
            'deadline' => 'DT_DEADLINE',
            'status' => 'STATUS',
        ];
        // Keep default behaviour for tickets: status then date.
        if ($type === 2) {
            $map['date'] = 'DT';
        }
        return $map;
    }

    /**
     * @return array{items:list<array>, total:int, folders:list<array>}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_news')) {
            return ['items' => [], 'total' => 0, 'folders' => []];
        }
        $type = isset($opts['type']) ? (int)$opts['type'] : 0;
        $status = isset($opts['status']) ? (int)$opts['status'] : -1;
        $q = trim((string)($opts['q'] ?? ''));
        $pid = isset($opts['pid']) ? (int)$opts['pid'] : 0;
        $limit = (int)($opts['limit'] ?? 40);
        if ($limit < 0) {
            $limit = 0;
        } elseif ($limit > 0) {
            $limit = min(3000, max(1, $limit));
        }
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $userId = (int)($opts['user_id'] ?? 0);
        $unread = !empty($opts['unread']) && $type !== 4;
        $unsigned = !empty($opts['unsigned']) && $type !== 4;
        $overdue = !empty($opts['overdue']) && $type === 2;
        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = ($type === 2)
                ? 'STATUS ASC, DT DESC, ID DESC'
                : 'DT DESC, ID DESC';
        }

        $pdo = Database::pdo();
        $where = ['DISABLED = 0'];
        $params = [];
        $flatMode = $unread || $unsigned || $overdue;

        // Favorites virtual type
        if ($type === 4) {
            $favIds = NewsFavoritesRepository::favoriteIds($userId);
            if (!$favIds) {
                return ['items' => [], 'total' => 0, 'folders' => []];
            }
            $where[] = 'ID IN (' . implode(',', array_map('intval', $favIds)) . ')';
            $where[] = 'HAS_CHILDREN = 0';
        } elseif ($flatMode) {
            // Flat leaves across folders (unread / unsigned / overdue)
            if (($unread || $unsigned) && ($userId < 1 || !Database::tableExists('base_views'))) {
                return ['items' => [], 'total' => 0, 'folders' => []];
            }
            if ($type > 0 && $type < 4) {
                $where[] = 'TYPE = ?';
                $params[] = $type;
            }
            $archiveSql = self::sqlExcludeArchiveChildren('base_news');
            if ($archiveSql !== '') {
                $where[] = $archiveSql;
            }
            $deniedSql = self::sqlExcludeInaccessibleFolders($userId, 'base_news');
            if ($deniedSql !== '') {
                $where[] = $deniedSql;
            }
            if ($unread) {
                $where[] = 'ID NOT IN (
                    SELECT v.ID_OBJ FROM base_views v
                    WHERE v.TYPE_OBJ = \'base_news\' AND v.ID_USER = ?
                )';
                $params[] = $userId;
            }
            if ($unsigned) {
                $where[] = 'SIGN_REQ = 1';
                $where[] = 'ID NOT IN (
                    SELECT v.ID_OBJ FROM base_views v
                    WHERE v.TYPE_OBJ = \'base_news_sign\' AND v.ID_USER = ?
                )';
                $params[] = $userId;
            }
            if ($overdue) {
                $where[] = 'HAS_CHILDREN = 0';
                $where[] = 'STATUS = 1';
                $where[] = 'DT_DEADLINE > 0 AND DT_DEADLINE < ?';
                $params[] = time();
            }
        } else {
            if ($pid > 0) {
                $where[] = 'PID = ?';
                $params[] = $pid;
            } else {
                $where[] = '(PID = 0 OR PID IS NULL)';
            }
            if ($type > 0 && $type < 4) {
                $where[] = 'TYPE = ?';
                $params[] = $type;
            }
        }

        if ($status >= 0 && !$overdue) {
            $where[] = 'STATUS = ?';
            $params[] = $status;
        }
        if ($overdue && !$flatMode) {
            // Non-flat overdue: still apply deadline predicate when browsing a folder.
            $where[] = 'HAS_CHILDREN = 0';
            $where[] = 'STATUS = 1';
            $where[] = 'DT_DEADLINE > 0 AND DT_DEADLINE < ?';
            $params[] = time();
        }
        if (!$flatMode && $userId > 0) {
            $deniedSql = self::sqlExcludeInaccessibleFolders($userId, 'base_news');
            if ($deniedSql !== '') {
                $where[] = $deniedSql;
            }
        }
        if ($q !== '') {
            $where[] = '(NAME LIKE ? OR SHORT LIKE ? OR BIG LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        // Assignee filter (USERS_RESP packed as "#1#,#2#"): tickets where the user is responsible.
        $respUserId = (int)($opts['resp_user_id'] ?? 0);
        if ($respUserId > 0) {
            $where[] = 'USERS_RESP LIKE ?';
            $params[] = '%#' . $respUserId . '#%';
        }
        if ($userId > 0 && !Auth::isSuperAdmin()) {
            $acc = self::accessWhereSql($userId, 'base_news');
            if ($acc['sql'] !== '') {
                $where[] = $acc['sql'];
                foreach ($acc['params'] as $p) {
                    $params[] = $p;
                }
            }
        }

        $sqlWhere = implode(' AND ', $where);

        // Folders in current scope (HAS_CHILDREN=1); flat unread/unsigned modes are leaves only
        $folders = [];
        if ($type !== 4 && !$flatMode) {
            $folderWhere = $sqlWhere . ' AND HAS_CHILDREN = 1';
            $stF = $pdo->prepare(
                "SELECT ID, DT, ID_USER, NAME, SHORT, TYPE, STATUS, PID, HAS_CHILDREN, IGNORE_FOLDER
                 FROM base_news WHERE $folderWhere ORDER BY NAME ASC"
            );
            $stF->execute($params);
            $folders = $stF->fetchAll() ?: [];
        }

        // Items: not folders
        $itemWhere = $sqlWhere . ' AND HAS_CHILDREN = 0';
        $stCount = $pdo->prepare("SELECT COUNT(*) FROM base_news WHERE $itemWhere");
        $stCount->execute($params);
        $total = (int)$stCount->fetchColumn();

        $st = $pdo->prepare(
            "SELECT ID, DT, ID_USER, NAME, SHORT, TYPE, STATUS, DT_DEADLINE, ID_CURATOR, DT_UPDATE,
                    USERS_RESP, PID, HAS_CHILDREN, ACCESS_GROUP, ACCESS_GROUP2, ACCESS_USER
             FROM base_news
             WHERE $itemWhere
             ORDER BY $order"
            . ($limit > 0 ? " LIMIT $limit OFFSET $offset" : '')
        );
        $st->execute($params);
        $items = $st->fetchAll() ?: [];
        return ['items' => $items, 'total' => $total, 'folders' => $folders];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_news')) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_news WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch();
        return $row ?: null;
    }

    /** Breadcrumb folders from root to $pid. */
    public static function breadcrumbs(int $pid): array
    {
        $chain = [];
        $guard = 0;
        while ($pid > 0 && $guard++ < 20) {
            $row = self::find($pid);
            if (!$row) {
                break;
            }
            array_unshift($chain, [
                'ID' => (int)$row['ID'],
                'NAME' => (string)$row['NAME'],
                'TYPE' => (int)$row['TYPE'],
            ]);
            $pid = (int)$row['PID'];
        }
        return $chain;
    }

    /**
     * Ticket deadline from a Y-m-d form value: start of that day, so the ticket is
     * overdue on the deadline day itself (oper stored day start, not 23:59:59).
     * Keeps $current when it already falls on the same date.
     */
    public static function deadlineFromDate(string $ymd, int $current = 0): int
    {
        $ymd = trim($ymd);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) {
            return 0;
        }
        if ($current > 0 && date('Y-m-d', $current) === $ymd) {
            return $current;
        }
        $ts = mktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
        return $ts !== false ? (int)$ts : 0;
    }

    /** Parse USERS_RESP "#1#,#2#" → user ids. */
    public static function parseUserList(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        preg_match_all('/#?(\d+)#?/', $raw, $m);
        $ids = [];
        foreach ($m[1] ?? [] as $id) {
            $n = (int)$id;
            if ($n > 0) {
                $ids[$n] = $n;
            }
        }
        return array_values($ids);
    }

    /** Minute grid for task time selects (oper-style). */
    public static function taskTimeMinuteStep(): int
    {
        return 5;
    }

    /** @return list<int> */
    public static function taskTimeHourOptions(): array
    {
        $out = [];
        for ($h = 0; $h <= 23; $h++) {
            $out[] = $h;
        }
        return $out;
    }

    /** @return list<int> minutes 0,5,…,55 */
    public static function taskTimeMinuteOptions(): array
    {
        $step = self::taskTimeMinuteStep();
        $out = [];
        for ($m = 0; $m < 60; $m += $step) {
            $out[] = $m;
        }
        return $out;
    }

    /**
     * Duration presets (minutes). 0 = clear / unset.
     *
     * @return list<int>
     */
    public static function taskDurationOptions(): array
    {
        return [0, 5, 10, 15, 20, 30, 45, 60, 90, 120, 150, 180, 240, 300, 360, 480];
    }

    /** Default duration (minutes) when hour is picked and duration was empty. */
    public static function taskDurationDefaultMin(): int
    {
        return 10;
    }

    public static function roundTaskMinute(int $minute): int
    {
        $step = self::taskTimeMinuteStep();
        $m = (int)round($minute / $step) * $step;
        if ($m >= 60) {
            return 60 - $step;
        }
        return max(0, $m);
    }

    /**
     * Timed-task fields from ticket / comment POST.
     * Day = execution date (TASK_EXEC_DATE), not DT_DEADLINE.
     * Accepts TASK_START_TIME=HH:MM or TASK_HOUR + TASK_MINUTE (5-min grid).
     *
     * @param array<string,mixed> $post
     * @return array{DT_STARTLINE:int,TIME_SEC:int,ALLOW_PARALLEL:int}
     */
    public static function taskTimeFromPost(array $post, int $execDayTs): array
    {
        $timeHm = trim((string)($post['TASK_START_TIME'] ?? ''));
        if ($timeHm === '' && (isset($post['TASK_HOUR']) || isset($post['TASK_MINUTE']))) {
            $hourRaw = trim((string)($post['TASK_HOUR'] ?? ''));
            $minRaw = trim((string)($post['TASK_MINUTE'] ?? ''));
            if ($hourRaw !== '' && $minRaw !== '') {
                $h = max(0, min(23, (int)$hourRaw));
                $m = self::roundTaskMinute((int)$minRaw);
                $timeHm = sprintf('%02d:%02d', $h, $m);
            }
        }
        $durMin = max(0, (int)($post['TASK_DURATION_MIN'] ?? 0));
        $allowParallel = !empty($post['ALLOW_PARALLEL']) ? 1 : 0;
        if ($timeHm !== '' && $durMin > 0 && $execDayTs > 0
            && preg_match('/^(\d{1,2}):(\d{2})$/', $timeHm, $m)
        ) {
            $minute = self::roundTaskMinute((int)$m[2]);
            $start = (int)mktime(
                (int)$m[1],
                $minute,
                0,
                (int)date('n', $execDayTs),
                (int)date('j', $execDayTs),
                (int)date('Y', $execDayTs)
            );
            return [
                'DT_STARTLINE' => $start,
                'TIME_SEC' => $durMin * 60,
                'ALLOW_PARALLEL' => $allowParallel,
            ];
        }
        return [
            'DT_STARTLINE' => 0,
            'TIME_SEC' => 0,
            'ALLOW_PARALLEL' => 1,
        ];
    }

    /**
     * Execution day from TASK_EXEC_DATE / TASK_DATE (Y-m-d). Not the ticket deadline.
     */
    public static function taskExecDateFromPost(array $post, int $fallbackTs = 0): int
    {
        $raw = trim((string)($post['TASK_EXEC_DATE'] ?? $post['TASK_DATE'] ?? ''));
        if ($raw === '') {
            if ($fallbackTs <= 0) {
                return 0;
            }
            return (int)mktime(0, 0, 0, (int)date('n', $fallbackTs), (int)date('j', $fallbackTs), (int)date('Y', $fallbackTs));
        }
        return self::deadlineFromDate($raw, $fallbackTs);
    }

    /**
     * Build patch + human change line for STATUS_UPDATE comments.
     *
     * @param array<string,mixed> $post
     * @param array<string,mixed> $row
     * @return array{patch:array<string,int>,changed:bool,summary:string}
     */
    public static function taskTimeChangeFromPost(array $post, array $row): array
    {
        $oldStart = (int)($row['DT_STARTLINE'] ?? 0);
        $oldSec = (int)($row['TIME_SEC'] ?? 0);
        $oldPar = (int)($row['ALLOW_PARALLEL'] ?? 1);
        $fallbackDay = $oldStart > 0 ? $oldStart : (int)($row['DT_DEADLINE'] ?? 0);
        $execDay = self::taskExecDateFromPost($post, $fallbackDay);
        $hourPosted = array_key_exists('TASK_HOUR', $post) || array_key_exists('TASK_MINUTE', $post)
            || array_key_exists('TASK_START_TIME', $post)
            || array_key_exists('TASK_DURATION_MIN', $post)
            || array_key_exists('TASK_EXEC_DATE', $post)
            || array_key_exists('TASK_DATE', $post);
        if (!$hourPosted) {
            return ['patch' => [], 'changed' => false, 'summary' => ''];
        }
        $patch = self::taskTimeFromPost($post, $execDay);
        $changed = (int)$patch['DT_STARTLINE'] !== $oldStart
            || (int)$patch['TIME_SEC'] !== $oldSec
            || (int)$patch['ALLOW_PARALLEL'] !== $oldPar;
        if (!$changed) {
            return ['patch' => [], 'changed' => false, 'summary' => ''];
        }
        if ((int)$patch['TIME_SEC'] > 0 && (int)$patch['DT_STARTLINE'] > 0) {
            $summary = t('core.ticket.exec_changed', [
                'when' => date('d.m.Y H:i', (int)$patch['DT_STARTLINE']),
                'mins' => (string)(int)round(((int)$patch['TIME_SEC']) / 60),
            ]);
        } else {
            $summary = t('core.ticket.exec_cleared');
        }
        return ['patch' => $patch, 'changed' => true, 'summary' => $summary];
    }

    /** Encode ids as oper-style #1#,#2# list (empty = everyone / no restriction). */
    public static function encodeIdList(array $ids): string
    {
        $clean = [];
        foreach ($ids as $id) {
            $n = (int)$id;
            if ($n > 0) {
                $clean[$n] = $n;
            }
        }
        if (!$clean) {
            return '';
        }
        return '#' . implode('#,#', array_values($clean)) . '#';
    }

    public static function idInAccessList(string $raw, int $id): bool
    {
        if ($id < 1) {
            return false;
        }
        $raw = trim($raw);
        if ($raw === '' || $raw === '0') {
            return false;
        }
        if ($raw === (string)$id) {
            return true;
        }
        return strpos($raw, '#' . $id . '#') !== false;
    }

    /** Allowed ACCESS_* columns for SUPERADMIN grant tool. @return list<string> */
    public static function accessGrantFields(): array
    {
        return ['ACCESS_GROUP', 'ACCESS_GROUP2', 'ACCESS_USER'];
    }

    /** Normalize form field name → column, or null. */
    public static function normalizeAccessGrantField(string $field): ?string
    {
        $map = [
            'ACCESS_GROUP' => 'ACCESS_GROUP',
            'access_group' => 'ACCESS_GROUP',
            'ACCESS_GROUP2' => 'ACCESS_GROUP2',
            'access_group2' => 'ACCESS_GROUP2',
            'ACCESS_USER' => 'ACCESS_USER',
            'access_user' => 'ACCESS_USER',
        ];
        $key = trim($field);
        return $map[$key] ?? null;
    }

    /**
     * If $findId is in the list, return list with $addId appended (idempotent).
     * Null when $findId is absent (open / other restriction).
     *
     * @return array{changed:bool, value:string}|null
     */
    public static function accessListWithGrant(string $raw, int $findId, int $addId): ?array
    {
        if ($findId < 1 || $addId < 1 || $findId === $addId) {
            return null;
        }
        if (!self::idInAccessList($raw, $findId)) {
            return null;
        }
        $ids = self::parseUserList($raw);
        if (in_array($addId, $ids, true)) {
            return ['changed' => false, 'value' => self::encodeIdList($ids)];
        }
        $ids[] = $addId;
        return ['changed' => true, 'value' => self::encodeIdList($ids)];
    }

    /**
     * Preview rows that would gain $addId on $field when $findId is already listed.
     *
     * @return array{
     *   field:string,
     *   find_id:int,
     *   add_id:int,
     *   total:int,
     *   already:int,
     *   samples:list<array{id:int,type:int,name:string,disabled:int,before:string,after:string,already:bool}>
     * }
     */
    public static function previewAccessGrant(string $field, int $findId, int $addId, int $limit = 50): array
    {
        $col = self::normalizeAccessGrantField($field);
        $out = [
            'field' => $col ?? '',
            'find_id' => $findId,
            'add_id' => $addId,
            'total' => 0,
            'already' => 0,
            'samples' => [],
        ];
        if ($col === null || $findId < 1 || $addId < 1 || $findId === $addId
            || !Database::tableExists('base_news')
            || !Database::columnExists('base_news', $col)
        ) {
            return $out;
        }
        if ($limit < 1) {
            $limit = 50;
        }
        if ($limit > 200) {
            $limit = 200;
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            "SELECT ID, TYPE, NAME, DISABLED, `{$col}` AS access_raw
             FROM base_news
             WHERE `{$col}` IS NOT NULL AND `{$col}` <> '' AND `{$col}` <> '0'
               AND (`{$col}` = ? OR `{$col}` LIKE ?)
             ORDER BY ID DESC"
        );
        $st->execute([(string)$findId, '%#' . $findId . '#%']);
        $samples = [];
        foreach ($st->fetchAll() as $row) {
            $raw = (string)($row['access_raw'] ?? '');
            $grant = self::accessListWithGrant($raw, $findId, $addId);
            if ($grant === null) {
                continue;
            }
            $out['total']++;
            if (!$grant['changed']) {
                // Y already present — count only; do not clutter preview with no-ops.
                $out['already']++;
                continue;
            }
            if (count($samples) < $limit) {
                $samples[] = [
                    'id' => (int)$row['ID'],
                    'type' => (int)$row['TYPE'],
                    'name' => (string)($row['NAME'] ?? ''),
                    'disabled' => (int)($row['DISABLED'] ?? 0),
                    'before' => $raw,
                    'after' => $grant['value'],
                    'already' => false,
                ];
            }
        }
        $out['samples'] = $samples;
        return $out;
    }

    /**
     * Apply grant: append $addId wherever $findId is already in $field.
     *
     * @return array{updated:int, skipped_already:int, total:int}
     */
    public static function applyAccessGrant(string $field, int $findId, int $addId): array
    {
        $col = self::normalizeAccessGrantField($field);
        $result = ['updated' => 0, 'skipped_already' => 0, 'total' => 0];
        if ($col === null || $findId < 1 || $addId < 1 || $findId === $addId
            || !Database::tableExists('base_news')
            || !Database::columnExists('base_news', $col)
        ) {
            return $result;
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            "SELECT ID, `{$col}` AS access_raw
             FROM base_news
             WHERE `{$col}` IS NOT NULL AND `{$col}` <> '' AND `{$col}` <> '0'
               AND (`{$col}` = ? OR `{$col}` LIKE ?)
             ORDER BY ID ASC"
        );
        $st->execute([(string)$findId, '%#' . $findId . '#%']);
        $upd = $pdo->prepare("UPDATE base_news SET `{$col}` = ? WHERE ID = ? AND `{$col}` = ?");
        foreach ($st->fetchAll() as $row) {
            $raw = (string)($row['access_raw'] ?? '');
            $grant = self::accessListWithGrant($raw, $findId, $addId);
            if ($grant === null) {
                continue;
            }
            $result['total']++;
            if (!$grant['changed']) {
                $result['skipped_already']++;
                continue;
            }
            $upd->execute([$grant['value'], (int)$row['ID'], $raw]);
            if ($upd->rowCount() > 0) {
                $result['updated']++;
            } else {
                // Concurrent change or already equal after race — recount as skip.
                $result['skipped_already']++;
            }
        }
        return $result;
    }

    public static function canView(array $row, int $userId): bool
    {
        if (!self::canViewRowAcl($row, $userId)) {
            return false;
        }
        if ($userId < 1 || Auth::isSuperAdmin()) {
            return true;
        }
        // Folder ACL inherits: open leaf under a director-only folder must stay hidden.
        $pid = (int)($row['PID'] ?? 0);
        $guard = 0;
        while ($pid > 0 && $guard++ < 64) {
            $parent = self::find($pid);
            if ($parent === null) {
                break;
            }
            if (!self::canViewRowAcl($parent, $userId)) {
                return false;
            }
            $pid = (int)($parent['PID'] ?? 0);
        }
        return true;
    }

    /** Row-local ACCESS_* / author rules (no ancestor walk). */
    public static function canViewRowAcl(array $row, int $userId): bool
    {
        if ((int)($row['DISABLED'] ?? 0) === 1) {
            return Auth::isSuperAdmin();
        }
        if ($userId < 1) {
            return false;
        }
        if (Auth::isSuperAdmin()) {
            return true;
        }
        $author = (int)($row['ID_USER'] ?? 0);
        if ($author === $userId) {
            return true;
        }
        $type = (int)($row['TYPE'] ?? 0);
        $g1 = (string)($row['ACCESS_GROUP'] ?? '');
        $g2 = (string)($row['ACCESS_GROUP2'] ?? '');
        $au = (string)($row['ACCESS_USER'] ?? '');
        $emptyG1 = ($g1 === '' || $g1 === '0');
        $emptyG2 = ($g2 === '' || $g2 === '0');
        $emptyAu = ($au === '' || $au === '0');

        if ($type === 3) {
            return self::idInAccessList($au, $userId);
        }

        // Role without SHOW_NEWS cannot see "everyone" (no group / no users) items
        if ($emptyG1 && $emptyAu && !Auth::capability('SHOW_NEWS')) {
            return false;
        }

        if ($type === 0) {
            $after = self::userShowNewsAfter($userId);
            if ($after > 0 && (int)($row['DT'] ?? 0) < $after) {
                return false;
            }
        }

        $okG1 = $emptyG1 || self::idInAccessList($g1, Auth::statusId());
        $okG2 = $emptyG2 || self::idInAccessList($g2, Auth::statusId2());
        $okAu = $emptyAu || self::idInAccessList($au, $userId);
        return $okG1 && $okG2 && $okAu;
    }

    /**
     * Folder ids the user cannot open (own ACL or under a denied ancestor), for SQL PID filters.
     *
     * @return list<int>
     */
    public static function inaccessibleFolderIds(int $userId): array
    {
        static $cache = [];
        if ($userId < 1 || Auth::isSuperAdmin()) {
            return [];
        }
        if (isset($cache[$userId])) {
            return $cache[$userId];
        }
        if (!Database::tableExists('base_news')) {
            return $cache[$userId] = [];
        }
        $st = Database::pdo()->query(
            'SELECT ID, PID, DISABLED, TYPE, DT, ID_USER, ACCESS_GROUP, ACCESS_GROUP2, ACCESS_USER, HAS_CHILDREN
             FROM base_news WHERE DISABLED = 0 AND HAS_CHILDREN = 1'
        );
        if (!$st) {
            return $cache[$userId] = [];
        }
        /** @var array<int, array<string,mixed>> $byId */
        $byId = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $id = (int)($row['ID'] ?? 0);
            if ($id > 0) {
                $byId[$id] = $row;
            }
        }
        $denied = [];
        foreach ($byId as $id => $row) {
            if (!self::canViewRowAcl($row, $userId)) {
                $denied[$id] = true;
                continue;
            }
            $pid = (int)($row['PID'] ?? 0);
            $guard = 0;
            while ($pid > 0 && $guard++ < 64) {
                if (isset($denied[$pid])) {
                    $denied[$id] = true;
                    break;
                }
                $parent = $byId[$pid] ?? null;
                if ($parent === null) {
                    break;
                }
                if (!self::canViewRowAcl($parent, $userId)) {
                    $denied[$id] = true;
                    $denied[$pid] = true;
                    break;
                }
                $pid = (int)($parent['PID'] ?? 0);
            }
        }
        // Descendants of denied folders are denied even if their own ACL is open.
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($byId as $id => $row) {
                if (isset($denied[$id])) {
                    continue;
                }
                $pid = (int)($row['PID'] ?? 0);
                if ($pid > 0 && isset($denied[$pid])) {
                    $denied[$id] = true;
                    $changed = true;
                }
            }
        }
        return $cache[$userId] = array_map('intval', array_keys($denied));
    }

    /** SQL: hide rows whose parent folder is inaccessible to $userId. Empty when none. */
    public static function sqlExcludeInaccessibleFolders(int $userId, string $tableOrAlias = ''): string
    {
        $ids = self::inaccessibleFolderIds($userId);
        if ($ids === []) {
            return '';
        }
        $col = $tableOrAlias !== '' ? $tableOrAlias . '.PID' : 'PID';
        return 'IFNULL(' . $col . ', 0) NOT IN (' . implode(',', array_map('intval', $ids)) . ')';
    }

    private static function userShowNewsAfter(int $userId): int
    {
        static $cache = [];
        if (array_key_exists($userId, $cache)) {
            return $cache[$userId];
        }
        $u = UsersRepository::find($userId);
        return $cache[$userId] = (int)($u['showNewsAfter'] ?? 0);
    }

    /**
     * SQL access filter for non-superadmin (oper list/notices predicates).
     * @return array{sql:string,params:list<mixed>}
     */
    public static function accessWhereSql(int $userId, string $alias = 'base_news'): array
    {
        if ($userId < 1 || Auth::isSuperAdmin()) {
            return ['sql' => '', 'params' => []];
        }
        $a = $alias !== '' ? $alias . '.' : '';
        $group = Auth::statusId();
        $group2 = Auth::statusId2();
        $showNews = Auth::capability('SHOW_NEWS');
        $params = [];

        // Params must follow placeholder order in the final SQL string.
        $dm = '(' . $a . 'TYPE = 3 AND (' . $a . 'ID_USER = ? OR ' . $a . 'ACCESS_USER = ? OR ' . $a . 'ACCESS_USER LIKE ?))';
        $params[] = $userId;
        $params[] = (string)$userId;
        $params[] = '%#' . $userId . '#%';

        $g1Empty = '(' . $a . 'ACCESS_GROUP = \'\' OR ' . $a . 'ACCESS_GROUP = \'0\' OR ' . $a . 'ACCESS_GROUP IS NULL)';
        $g2Empty = '(' . $a . 'ACCESS_GROUP2 = \'\' OR ' . $a . 'ACCESS_GROUP2 = \'0\' OR ' . $a . 'ACCESS_GROUP2 IS NULL)';
        $auEmpty = '(' . $a . 'ACCESS_USER = \'\' OR ' . $a . 'ACCESS_USER = \'0\' OR ' . $a . 'ACCESS_USER IS NULL)';

        $g1Ok = '(' . $g1Empty . ' OR ' . $a . 'ACCESS_GROUP = ? OR ' . $a . 'ACCESS_GROUP LIKE ?)';
        $g2Ok = '(' . $g2Empty . ' OR ' . $a . 'ACCESS_GROUP2 = ? OR ' . $a . 'ACCESS_GROUP2 LIKE ?)';
        $auOk = '(' . $auEmpty . ' OR ' . $a . 'ACCESS_USER = ? OR ' . $a . 'ACCESS_USER LIKE ?)';

        $everyoneOk = $showNews
            ? '1=1'
            : 'NOT (' . $g1Empty . ' AND ' . $auEmpty . ')';

        // ID_USER ? comes before ACCESS_* placeholders inside nonDm
        $nonDm = '(' . $a . 'TYPE <> 3 AND (' . $a . 'ID_USER = ? OR ((' . $g1Ok . ') AND (' . $g2Ok . ') AND (' . $auOk . ') AND (' . $everyoneOk . '))))';
        $params[] = $userId;
        $params[] = (string)$group;
        $params[] = '%#' . $group . '#%';
        $params[] = (string)$group2;
        $params[] = '%#' . $group2 . '#%';
        $params[] = (string)$userId;
        $params[] = '%#' . $userId . '#%';

        $after = self::userShowNewsAfter($userId);
        $newsAfter = '';
        if ($after > 0) {
            $newsAfter = ' AND NOT (' . $a . 'TYPE = 0 AND ' . $a . 'DT < ?)';
            $params[] = $after;
        }

        return ['sql' => '((' . $dm . ') OR (' . $nonDm . '))' . $newsAfter, 'params' => $params];
    }

    public static function canEdit(array $row, int $userId): bool
    {
        if (!self::canView($row, $userId)) {
            return false;
        }
        if (Auth::isSuperAdmin()) {
            return true;
        }
        if ((int)$row['TYPE'] === 2) {
            return $userId > 0 && (
                (int)$row['ID_USER'] === $userId
                || (int)$row['ID_CURATOR'] === $userId
                || in_array($userId, self::parseUserList((string)($row['USERS_RESP'] ?? '')), true)
            );
        }
        return $userId > 0 && (
            (int)$row['ID_USER'] === $userId
            || (int)$row['ID_CURATOR'] === $userId
        );
    }

    public static function canManageTicket(array $row, int $userId): bool
    {
        if ((int)$row['TYPE'] !== 2 || $userId < 1) {
            return false;
        }
        if (Auth::isSuperAdmin()) {
            return true;
        }
        return (int)$row['ID_CURATOR'] === $userId
            || (int)$row['ID_USER'] === $userId
            || in_array($userId, self::parseUserList((string)($row['USERS_RESP'] ?? '')), true);
    }

    /** Normalize COMMENT_PURGE_LIMIT: 0 = off, otherwise 1…100000. */
    public static function normalizeCommentPurgeLimit($raw): int
    {
        $n = (int)$raw;
        if ($n < 1) {
            return 0;
        }
        return min(100000, $n);
    }

    /** @param array{NAME:string,BIG?:string,SHORT?:string,TYPE:int,STATUS?:int,ID_CURATOR?:int,DT_DEADLINE?:int,PID?:int,HAS_CHILDREN?:int,USERS_RESP?:string,ACCESS_USER?:string,PID_CONTRACT?:int,COMMENTS_LOCKED?:int,COMMENT_PURGE_LIMIT?:int} $data */
    public static function create(array $data, int $authorId): int
    {
        $now = time();
        $type = (int)($data['TYPE'] ?? 1);
        $status = isset($data['STATUS']) ? (int)$data['STATUS'] : ($type === 2 ? 1 : 0);
        $hasChildren = !empty($data['HAS_CHILDREN']) ? 1 : 0;
        $ignoreFolder = $hasChildren && !empty($data['IGNORE_FOLDER']) ? 1 : 0;
        $signReq = (!$hasChildren && !empty($data['SIGN_REQ'])) ? 1 : 0;
        $pidContract = max(0, (int)($data['PID_CONTRACT'] ?? 0));
        $purgeLimit = $hasChildren ? 0 : self::normalizeCommentPurgeLimit($data['COMMENT_PURGE_LIMIT'] ?? 0);
        $accessGroup = (string)($data['ACCESS_GROUP'] ?? '');
        $accessGroup2 = (string)($data['ACCESS_GROUP2'] ?? '');
        $accessUser = (string)($data['ACCESS_USER'] ?? '');
        if ($type === 3) {
            $accessGroup = '';
            $accessGroup2 = '';
        }
        if ($hasChildren) {
            $status = 0;
            $signReq = 0;
            $data['ID_CURATOR'] = 0;
            $data['USERS_RESP'] = '';
            $data['DT_DEADLINE'] = 0;
            $data['DT_STARTLINE'] = 0;
            $data['TIME_SEC'] = 0;
        }
        $dtStartline = (int)($data['DT_STARTLINE'] ?? 0);
        $timeSec = max(0, (int)($data['TIME_SEC'] ?? 0));
        $allowParallel = array_key_exists('ALLOW_PARALLEL', $data)
            ? (!empty($data['ALLOW_PARALLEL']) ? 1 : 0)
            : ($timeSec > 0 ? 0 : 1);
        $hasPurgeCol = Database::columnExists('base_news', 'COMMENT_PURGE_LIMIT');
        $hasTimeSec = Database::columnExists('base_news', 'TIME_SEC');
        $hasAllowParallel = Database::columnExists('base_news', 'ALLOW_PARALLEL');
        $sql = 'INSERT INTO base_news SET
                DT=?, ID_USER=?, NAME=?, SHORT=?, BIG=?, ACCESS_GROUP=?, ACCESS_GROUP2=?, ACCESS_USER=?,
                TYPE=?, DISABLED=0, STATUS=?, USERS_WATCHED=?, SIGN_REQ=?, USERS_SIGNED=?, COMMENTS_LOCKED=?,
                DT_DEADLINE=?, USERS_RESP=?, DT_STARTLINE=?, ID_CURATOR=?, PID=?, HAS_CHILDREN=?,
                ID_USER_UPDATE=?, DT_UPDATE=?, PID_CONTRACT=?, ID_OFFER_COMMENT=0, IGNORE_FOLDER=?';
        $params = [
            $now,
            $authorId,
            (string)($data['NAME'] ?? ''),
            (string)($data['SHORT'] ?? ''),
            (string)($data['BIG'] ?? ''),
            $accessGroup,
            $accessGroup2,
            $accessUser,
            $type,
            $status,
            '',
            $signReq,
            '',
            isset($data['COMMENTS_LOCKED']) ? (int)$data['COMMENTS_LOCKED'] : ($hasChildren ? 1 : 0),
            (int)($data['DT_DEADLINE'] ?? 0),
            (string)($data['USERS_RESP'] ?? ''),
            $dtStartline,
            (int)($data['ID_CURATOR'] ?? ($type === 2 && !$hasChildren ? $authorId : 0)),
            (int)($data['PID'] ?? 0),
            $hasChildren,
            $authorId,
            $now,
            $pidContract,
            $ignoreFolder,
        ];
        if ($hasTimeSec) {
            $sql .= ', TIME_SEC=?';
            $params[] = $timeSec;
        }
        if ($hasAllowParallel) {
            $sql .= ', ALLOW_PARALLEL=?';
            $params[] = $allowParallel;
        }
        if ($hasPurgeCol) {
            $sql .= ', COMMENT_PURGE_LIMIT=?';
            $params[] = $purgeLimit;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $newId = (int)Database::pdo()->lastInsertId();
        if ($type === 2 && !$hasChildren && class_exists('GcalSyncService')) {
            GcalSyncService::maybeEnqueue($newId, 'create');
        }
        EventBus::emit('core.news.created', [
            'id' => $newId,
            'type' => $type,
            'author_id' => $authorId,
            'users_resp' => (string)($data['USERS_RESP'] ?? ''),
            'has_children' => $hasChildren,
        ]);
        return $newId;
    }

    public static function update(int $id, array $data, int $editorId): void
    {
        if (class_exists('GcalSyncService', false) && GcalSyncService::isMirrorNews($id)) {
            $blocked = [
                'NAME', 'SHORT', 'BIG', 'DT_DEADLINE', 'DT_STARTLINE', 'TIME_SEC',
                'ALLOW_PARALLEL', 'USERS_RESP', 'ID_CURATOR', 'STATUS', 'TYPE',
            ];
            foreach ($blocked as $k) {
                unset($data[$k]);
            }
            if ($data === []) {
                return;
            }
        }
        $fields = [];
        $params = [];
        $map = [
            'NAME' => 'NAME',
            'SHORT' => 'SHORT',
            'BIG' => 'BIG',
            'TYPE' => 'TYPE',
            'STATUS' => 'STATUS',
            'ID_CURATOR' => 'ID_CURATOR',
            'DT_DEADLINE' => 'DT_DEADLINE',
            'DT_STARTLINE' => 'DT_STARTLINE',
            'TIME_SEC' => 'TIME_SEC',
            'ALLOW_PARALLEL' => 'ALLOW_PARALLEL',
            'ACCESS_GROUP' => 'ACCESS_GROUP',
            'ACCESS_GROUP2' => 'ACCESS_GROUP2',
            'ACCESS_USER' => 'ACCESS_USER',
            'SIGN_REQ' => 'SIGN_REQ',
            'PID' => 'PID',
            'HAS_CHILDREN' => 'HAS_CHILDREN',
            'IGNORE_FOLDER' => 'IGNORE_FOLDER',
            'USERS_RESP' => 'USERS_RESP',
            'COMMENTS_LOCKED' => 'COMMENTS_LOCKED',
            'PID_CONTRACT' => 'PID_CONTRACT',
            'COMMENT_PURGE_LIMIT' => 'COMMENT_PURGE_LIMIT',
        ];
        if (array_key_exists('TIME_SEC', $data) && !Database::columnExists('base_news', 'TIME_SEC')) {
            unset($data['TIME_SEC'], $map['TIME_SEC']);
        }
        if (array_key_exists('ALLOW_PARALLEL', $data) && !Database::columnExists('base_news', 'ALLOW_PARALLEL')) {
            unset($data['ALLOW_PARALLEL'], $map['ALLOW_PARALLEL']);
        }
        if (array_key_exists('HAS_CHILDREN', $data) && empty($data['HAS_CHILDREN'])) {
            $data['IGNORE_FOLDER'] = 0;
        } elseif (array_key_exists('IGNORE_FOLDER', $data) && array_key_exists('HAS_CHILDREN', $data)) {
            $data['IGNORE_FOLDER'] = !empty($data['HAS_CHILDREN']) && !empty($data['IGNORE_FOLDER']) ? 1 : 0;
        }
        if (array_key_exists('HAS_CHILDREN', $data) && !empty($data['HAS_CHILDREN'])) {
            $data['SIGN_REQ'] = 0;
            $data['STATUS'] = 0;
            $data['ID_CURATOR'] = 0;
            $data['USERS_RESP'] = '';
            $data['DT_DEADLINE'] = 0;
            $data['DT_STARTLINE'] = 0;
            $data['TIME_SEC'] = 0;
            $data['COMMENT_PURGE_LIMIT'] = 0;
        }
        if (array_key_exists('TYPE', $data) && (int)$data['TYPE'] === 3) {
            $data['ACCESS_GROUP'] = '';
            $data['ACCESS_GROUP2'] = '';
        }
        if (array_key_exists('COMMENT_PURGE_LIMIT', $data)) {
            if (!Database::columnExists('base_news', 'COMMENT_PURGE_LIMIT')) {
                unset($data['COMMENT_PURGE_LIMIT']);
            } else {
                $data['COMMENT_PURGE_LIMIT'] = self::normalizeCommentPurgeLimit($data['COMMENT_PURGE_LIMIT']);
            }
        }
        foreach ($map as $key => $col) {
            if (array_key_exists($key, $data)) {
                $fields[] = "$col = ?";
                $params[] = $data[$key];
            }
        }
        if (!$fields) {
            return;
        }
        $old = self::find($id);
        if ($old) {
            // Text versions track BIG only — meta edits (status, deadline, …) must not
            // flood base_news_logs with identical bodies (e.g. staff_reports ensureTicketMeta).
            $bigChanging = array_key_exists('BIG', $data)
                && (string)$data['BIG'] !== (string)($old['BIG'] ?? '');
            if ($bigChanging) {
                NewsLogsRepository::maybeSnapshot($old, $editorId);
                if (empty($data['keep_signs'])) {
                    self::clearViewMarks($id, true, true);
                }
            }
        }
        $fields[] = 'ID_USER_UPDATE = ?';
        $params[] = $editorId;
        $fields[] = 'DT_UPDATE = ?';
        $params[] = time();
        $params[] = $id;
        $sql = 'UPDATE base_news SET ' . implode(', ', $fields) . ' WHERE ID = ?';
        Database::pdo()->prepare($sql)->execute($params);

        $type = array_key_exists('TYPE', $data) ? (int)$data['TYPE'] : (int)($old['TYPE'] ?? 0);
        $gcalKeys = [
            'STATUS', 'DT_DEADLINE', 'DT_STARTLINE', 'TIME_SEC', 'ALLOW_PARALLEL',
            'NAME', 'USERS_RESP', 'ID_CURATOR', 'TYPE',
        ];
        $touched = false;
        foreach ($gcalKeys as $k) {
            if (array_key_exists($k, $data)) {
                $touched = true;
                break;
            }
        }
        if ($type === 2 && $touched && class_exists('GcalSyncService')) {
            GcalSyncService::maybeEnqueue($id, 'update');
        }
        EventBus::emit('core.news.updated', [
            'id' => $id,
            'type' => $type,
            'editor_id' => $editorId,
            'changed' => array_values(array_intersect(array_keys($data), array_keys($map))),
            'assignees_changed' => array_key_exists('USERS_RESP', $data),
        ]);
        if (array_key_exists('COMMENT_PURGE_LIMIT', $data)
            && (int)$data['COMMENT_PURGE_LIMIT'] > 0
            && class_exists('CommentsRepository', false)
        ) {
            CommentsRepository::purgeOverLimit($id);
        }
    }

    public static function softDelete(int $id, int $editorId): void
    {
        $old = self::find($id);
        $st = Database::pdo()->prepare(
            'UPDATE base_news SET DISABLED=1, ID_USER_UPDATE=?, DT_UPDATE=? WHERE ID=?'
        );
        $st->execute([$editorId, time(), $id]);
        if ($old && (int)($old['TYPE'] ?? 0) === 2 && class_exists('GcalSyncService')) {
            GcalSyncService::enqueueDelete($id);
        }
    }

    /** Folder options for a type (HAS_CHILDREN=1). */
    public static function folderOptions(int $type, int $excludeId = 0): array
    {
        if (!Database::tableExists('base_news')) {
            return [];
        }
        $sql = 'SELECT ID, NAME, PID FROM base_news WHERE DISABLED=0 AND HAS_CHILDREN=1';
        $params = [];
        if ($type > 0 && $type < 4) {
            $sql .= ' AND TYPE = ?';
            $params[] = $type;
        }
        if ($excludeId > 0) {
            $sql .= ' AND ID <> ?';
            $params[] = $excludeId;
        }
        $sql .= ' ORDER BY NAME ASC';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll() ?: [];
    }

    public static function countsByType(int $userId): array
    {
        $out = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0];
        if (!Database::tableExists('base_news')) {
            return $out;
        }
        $excl = self::sqlExcludeArchiveChildren('base_news');
        $denied = $userId > 0 ? self::sqlExcludeInaccessibleFolders($userId, 'base_news') : '';
        $acc = $userId > 0 ? self::accessWhereSql($userId, 'base_news') : ['sql' => '', 'params' => []];
        $extra = '';
        $params = [];
        if ($excl !== '') {
            $extra .= ' AND ' . $excl;
        }
        if ($denied !== '') {
            $extra .= ' AND ' . $denied;
        }
        if ($acc['sql'] !== '') {
            $extra .= ' AND (' . $acc['sql'] . ')';
            $params = $acc['params'];
        }
        $st = Database::pdo()->prepare(
            'SELECT TYPE, COUNT(*) AS c FROM base_news
             WHERE DISABLED=0 AND HAS_CHILDREN=0 AND TYPE IN (0,1,2,3)'
            . $extra . '
             GROUP BY TYPE'
        );
        $st->execute($params);
        foreach ($st->fetchAll() ?: [] as $r) {
            $out[(int)$r['TYPE']] = (int)$r['c'];
        }
        // Folders count toward availability of a type tab (incl. archive folders themselves)
        $stF = Database::pdo()->prepare(
            'SELECT TYPE, COUNT(*) AS c FROM base_news
             WHERE DISABLED=0 AND HAS_CHILDREN=1 AND TYPE IN (0,1,2,3)'
            . ($acc['sql'] !== '' ? ' AND (' . $acc['sql'] . ')' : '') . '
             GROUP BY TYPE'
        );
        $stF->execute($acc['params']);
        foreach ($stF->fetchAll() ?: [] as $r) {
            $t = (int)$r['TYPE'];
            $out[$t] += (int)$r['c'];
        }
        $out[4] = count(NewsFavoritesRepository::favoriteIds($userId));
        $out[0] = $out[1] + $out[2] + $out[3];
        return $out;
    }

    /** @var list<int>|null */
    private static $archiveFolderIdsCache = null;
    /** @var list<int>|null */
    private static $archiveSubtreeIdsCache = null;

    public static function clearArchiveFolderCache(): void
    {
        self::$archiveFolderIdsCache = null;
        self::$archiveSubtreeIdsCache = null;
    }

    /**
     * Idempotent TYPE=2 archive folder (IGNORE_FOLDER=1) marked SHORT=[sys:{code}].
     * Mechanical tickets go here so they stay out of unread chips / flat feed.
     */
    public static function ensureSystemArchiveFolder(string $code, string $title = ''): int
    {
        $code = strtolower(preg_replace('/[^a-z0-9_]+/', '', $code) ?? '');
        if ($code === '' || !Database::tableExists('base_news')) {
            return 0;
        }
        $marker = '[sys:' . $code . ']';
        $st = Database::pdo()->prepare(
            "SELECT ID FROM base_news
             WHERE TYPE = 2 AND HAS_CHILDREN = 1 AND DISABLED = 0 AND SHORT = ?
             ORDER BY ID ASC LIMIT 1"
        );
        $st->execute([$marker]);
        $id = (int)($st->fetchColumn() ?: 0);
        if ($id > 0) {
            // Ensure archive flag stays on.
            if (Database::columnExists('base_news', 'IGNORE_FOLDER')) {
                Database::pdo()->prepare(
                    'UPDATE base_news SET IGNORE_FOLDER = 1 WHERE ID = ? AND IGNORE_FOLDER <> 1'
                )->execute([$id]);
                self::clearArchiveFolderCache();
            }
            return $id;
        }
        $name = trim($title);
        if ($name === '') {
            $name = t('core.news.sys_archive.' . $code);
            if ($name === '' || $name === ('core.news.sys_archive.' . $code)) {
                $name = t('core.news.sys_archive.default', ['code' => $code]);
            }
        }
        $authorId = max(1, (int)Auth::userId());
        $id = self::create([
            'TYPE' => 2,
            'NAME' => $name,
            'SHORT' => $marker,
            'BIG' => t('core.news.sys_archive.body'),
            'HAS_CHILDREN' => 1,
            'IGNORE_FOLDER' => 1,
            'PID' => 0,
            'COMMENTS_LOCKED' => 1,
        ], $authorId);
        self::clearArchiveFolderCache();
        return $id;
    }

    /** Move leaf tickets into a system archive folder. @param list<int> $newsIds @return int moved */
    public static function moveIntoArchiveFolder(array $newsIds, int $folderId): int
    {
        $folderId = max(0, $folderId);
        if ($folderId < 1) {
            return 0;
        }
        self::clearArchiveFolderCache();
        $row = self::find($folderId);
        if ($row === null || (int)($row['HAS_CHILDREN'] ?? 0) !== 1 || (int)($row['IGNORE_FOLDER'] ?? 0) !== 1) {
            return 0;
        }
        $ids = [];
        foreach ($newsIds as $id) {
            $n = (int)$id;
            if ($n > 0 && $n !== $folderId) {
                $ids[$n] = $n;
            }
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            "UPDATE base_news SET PID = ? WHERE ID IN ($ph) AND HAS_CHILDREN = 0 AND IFNULL(PID,0) <> ?"
        );
        $st->execute(array_merge([$folderId], $ids, [$folderId]));
        return $st->rowCount();
    }

    /** Folder IDs with IGNORE_FOLDER=1 (oper archive / «не приглашать»). */
    public static function archiveFolderIds(): array
    {
        if (self::$archiveFolderIdsCache !== null) {
            return self::$archiveFolderIdsCache;
        }
        self::$archiveFolderIdsCache = [];
        if (!Database::tableExists('base_news') || !Database::columnExists('base_news', 'IGNORE_FOLDER')) {
            return self::$archiveFolderIdsCache;
        }
        $rows = Database::pdo()->query(
            'SELECT ID FROM base_news
             WHERE DISABLED = 0 AND HAS_CHILDREN = 1 AND IGNORE_FOLDER = 1'
        )->fetchAll() ?: [];
        foreach ($rows as $r) {
            $id = (int)$r['ID'];
            if ($id > 0) {
                self::$archiveFolderIdsCache[] = $id;
            }
        }
        return self::$archiveFolderIdsCache;
    }

    /**
     * Archive roots + every folder under them (so nested leaves are excluded too).
     *
     * @return list<int>
     */
    public static function archiveSubtreeFolderIds(): array
    {
        if (self::$archiveSubtreeIdsCache !== null) {
            return self::$archiveSubtreeIdsCache;
        }
        $roots = self::archiveFolderIds();
        if ($roots === [] || !Database::tableExists('base_news')) {
            self::$archiveSubtreeIdsCache = [];
            return self::$archiveSubtreeIdsCache;
        }
        $cache =& self::$archiveSubtreeIdsCache;
        $parentOf = [];
        $st = Database::pdo()->query(
            'SELECT ID, IFNULL(PID, 0) AS PID FROM base_news
             WHERE DISABLED = 0 AND HAS_CHILDREN = 1'
        );
        if ($st) {
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $parentOf[(int)$row['ID']] = (int)$row['PID'];
            }
        }
        $under = [];
        foreach ($roots as $rid) {
            $under[$rid] = true;
        }
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($parentOf as $id => $pid) {
                if (isset($under[$id])) {
                    continue;
                }
                if ($pid > 0 && isset($under[$pid])) {
                    $under[$id] = true;
                    $changed = true;
                }
            }
        }
        $cache = array_map('intval', array_keys($under));
        return $cache;
    }

    /**
     * SQL condition (no leading AND): hide items whose parent is in an archive subtree.
     * Empty string when there are no archive folders.
     */
    public static function sqlExcludeArchiveChildren(string $tableOrAlias = ''): string
    {
        $ids = self::archiveSubtreeFolderIds();
        if (!$ids) {
            return '';
        }
        $col = $tableOrAlias !== '' ? $tableOrAlias . '.PID' : 'PID';
        return 'IFNULL(' . $col . ', 0) NOT IN (' . implode(',', array_map('intval', $ids)) . ')';
    }

    public static function isArchiveFolderId(int $folderId): bool
    {
        return $folderId > 0 && in_array($folderId, self::archiveFolderIds(), true);
    }

    /** True if the item sits under an archive folder (any depth). */
    public static function isInArchiveSubtree(array $row): bool
    {
        $pid = (int)($row['PID'] ?? 0);
        if ($pid < 1) {
            return false;
        }
        return in_array($pid, self::archiveSubtreeFolderIds(), true);
    }

    /** Direct children count (any DISABLED), used to lock HAS_CHILDREN. */
    public static function childCount(int $newsId): int
    {
        if ($newsId < 1 || !Database::tableExists('base_news')) {
            return 0;
        }
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_news WHERE PID = ?');
        $st->execute([$newsId]);
        return (int)$st->fetchColumn();
    }

    public static function markViewed(int $newsId, int $userId): void
    {
        // Demo readonly: GET /news/{id} must not flip shared read state for all guests.
        if (class_exists('DemoMode', false) && DemoMode::blocksHttpSideEffects()) {
            return;
        }
        self::ensureViewRow($newsId, $userId, 'base_news');
    }

    public static function hasSigned(int $newsId, int $userId): bool
    {
        if ($newsId < 1 || $userId < 1 || !Database::tableExists('base_views')) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_views WHERE ID_OBJ = ? AND TYPE_OBJ = ? AND ID_USER = ? LIMIT 1'
        );
        $st->execute([$newsId, 'base_news_sign', $userId]);
        return (bool)$st->fetchColumn();
    }

    /** Acknowledge SIGN_REQ by attaching a reply (oper newSign). */
    public static function markSigned(int $newsId, int $userId): void
    {
        self::ensureViewRow($newsId, $userId, 'base_news_sign');
    }

    private static function ensureViewRow(int $newsId, int $userId, string $typeObj): void
    {
        if ($newsId < 1 || $userId < 1 || !Database::tableExists('base_views')) {
            return;
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT ID FROM base_views WHERE ID_OBJ = ? AND TYPE_OBJ = ? AND ID_USER = ? LIMIT 1'
        );
        $st->execute([$newsId, $typeObj, $userId]);
        if ($st->fetchColumn()) {
            return;
        }
        $ins = $pdo->prepare(
            'INSERT INTO base_views SET DT = ?, ID_OBJ = ?, TYPE_OBJ = ?, ID_USER = ?'
        );
        $ins->execute([time(), $newsId, $typeObj, $userId]);
    }

    /** Clear read/sign marks when body changes (oper default). */
    public static function clearViewMarks(int $newsId, bool $reads = true, bool $signs = true): void
    {
        if ($newsId < 1 || !Database::tableExists('base_views')) {
            return;
        }
        $types = [];
        if ($reads) {
            $types[] = 'base_news';
        }
        if ($signs) {
            $types[] = 'base_news_sign';
        }
        if (!$types) {
            return;
        }
        $in = implode(',', array_map(static function ($t) {
            return Database::pdo()->quote($t);
        }, $types));
        Database::pdo()->prepare(
            "DELETE FROM base_views WHERE ID_OBJ = ? AND TYPE_OBJ IN ($in)"
        )->execute([$newsId]);
    }

    /** @return list<int> */
    public static function viewerIds(int $newsId): array
    {
        if ($newsId < 1 || !Database::tableExists('base_views')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID_USER FROM base_views WHERE ID_OBJ = ? AND TYPE_OBJ = ? ORDER BY DT ASC'
        );
        $st->execute([$newsId, 'base_news']);
        $ids = [];
        foreach ($st->fetchAll() as $r) {
            $id = (int)$r['ID_USER'];
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    /** @return array<int,int> newsId => comment count (via comments module when enabled) */
    public static function commentCounts(array $ids): array
    {
        $payload = EventBus::emit('comments.counts', [
            'ids' => array_values(array_filter(array_map('intval', $ids))),
            'counts' => [],
        ]);
        if (!is_array($payload)) {
            return [];
        }
        $counts = $payload['counts'] ?? [];
        return is_array($counts) ? $counts : [];
    }

    /** @return array<int,int> newsId => viewer count */
    public static function viewerCounts(array $ids): array
    {
        $out = [];
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || !Database::tableExists('base_views')) {
            return $out;
        }
        $in = implode(',', $ids);
        $rows = Database::pdo()->query(
            "SELECT ID_OBJ, COUNT(DISTINCT ID_USER) AS c FROM base_views
             WHERE TYPE_OBJ = 'base_news' AND ID_OBJ IN ($in) GROUP BY ID_OBJ"
        )->fetchAll();
        foreach ($rows as $r) {
            $out[(int)$r['ID_OBJ']] = (int)$r['c'];
        }
        return $out;
    }

    /** Group status names by IDs from #id# lists. */
    public static function groupNames(string $raw): array
    {
        $ids = self::parseUserList($raw);
        if (!$ids || !Database::tableExists('base_admin_statuses')) {
            return [];
        }
        $names = [];
        $map = UsersRepository::statusNames();
        foreach ($ids as $id) {
            $names[] = $map[$id] ?? ('#' . $id);
        }
        return $names;
    }

    /** HTML chips for ACCESS_GROUP / ACCESS_GROUP2 / ACCESS_USER. */
    public static function accessHtml(array $row): string
    {
        $parts = [];
        $g1 = self::groupNames((string)($row['ACCESS_GROUP'] ?? ''));
        $g2 = self::groupNames((string)($row['ACCESS_GROUP2'] ?? ''));
        $users = self::parseUserList((string)($row['ACCESS_USER'] ?? ''));
        foreach ($g1 as $name) {
            $parts[] = '<span class="access-chip is-group" title="' . te('core.news.access.group') . '">' . e($name) . '</span>';
        }
        foreach ($g2 as $name) {
            $parts[] = '<span class="access-chip is-group2" title="' . te('core.news.access.group2') . '">' . e($name) . '</span>';
        }
        foreach ($users as $uid) {
            $parts[] = UsersRepository::badgeHtml($uid, false);
        }
        if (!$parts) {
            return '<span class="muted">' . te('core.news.access.everyone') . '</span>';
        }
        return implode(' ', $parts);
    }

    /**
     * Machine-readable news/folder row for agent JSON.
     *
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>|null
     */
    public static function forAgent(?array $row, bool $withBody = false): ?array
    {
        if ($row === null) {
            return null;
        }
        $id = (int)($row['ID'] ?? 0);
        $type = (int)($row['TYPE'] ?? 0);
        $isFolder = (int)($row['HAS_CHILDREN'] ?? 0) === 1;
        $out = [
            'id' => $id,
            'type' => $type,
            'type_label' => self::typeLabel($type),
            'name' => (string)($row['NAME'] ?? ''),
            'short' => (string)($row['SHORT'] ?? ''),
            'dt' => (int)($row['DT'] ?? 0),
            'dt_update' => (int)($row['DT_UPDATE'] ?? 0),
            'id_user' => (int)($row['ID_USER'] ?? 0),
            'id_user_update' => (int)($row['ID_USER_UPDATE'] ?? 0),
            'pid' => (int)($row['PID'] ?? 0),
            'is_folder' => $isFolder,
            'ignore_folder' => !empty($row['IGNORE_FOLDER']) ? 1 : 0,
            'sign_req' => !empty($row['SIGN_REQ']) ? 1 : 0,
            'status' => (int)($row['STATUS'] ?? 0),
            'id_curator' => (int)($row['ID_CURATOR'] ?? 0),
            'dt_deadline' => (int)($row['DT_DEADLINE'] ?? 0),
            'users_resp' => self::parseUserList((string)($row['USERS_RESP'] ?? '')),
            'access_group' => self::parseUserList((string)($row['ACCESS_GROUP'] ?? '')),
            'access_group2' => self::parseUserList((string)($row['ACCESS_GROUP2'] ?? '')),
            'access_user' => self::parseUserList((string)($row['ACCESS_USER'] ?? '')),
            'comments_locked' => !empty($row['COMMENTS_LOCKED']) ? 1 : 0,
            'comment_purge_limit' => (int)($row['COMMENT_PURGE_LIMIT'] ?? 0),
            'disabled' => !empty($row['DISABLED']) ? 1 : 0,
        ];
        if ($withBody) {
            $out['body'] = (string)($row['BIG'] ?? '');
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public static function listForAgent(array $items, bool $withBody = false): array
    {
        $out = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $item = self::forAgent($row, $withBody);
            if ($item !== null) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * Normalize ACCESS_* POST value: id[], "#id#,#id#", or "1,2,3".
     *
     * @param mixed $raw
     */
    public static function accessFromPost($raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }
        if (is_array($raw)) {
            return self::encodeIdList(array_map('intval', $raw));
        }
        $s = trim((string)$raw);
        if ($s === '' || $s === '0') {
            return '';
        }
        if (strpos($s, '#') !== false) {
            return $s;
        }
        $parts = preg_split('/[,\s]+/', $s) ?: [];
        return self::encodeIdList(array_map('intval', $parts));
    }
}
