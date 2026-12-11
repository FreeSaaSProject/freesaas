<?php
declare(strict_types=1);

final class VacationsRepository
{
    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'v.ID',
            'user' => 'v.ID_USER',
            'type' => 'v.ID_TYPE',
            'start' => 'v.DT_START',
            'end' => 'v.DT_END',
        ];
    }

    /** Leave kinds in use: 1 paid, 2 unpaid (staff request it in the wizard; edit form is manager only). */
    public const TYPES = [1, 2];

    /** @var array<int,int>|null user id => role (status) id */
    private static $roleMap = null;

    public static function canSeeOthers(): bool
    {
        return Auth::capability('CAN_SEE_SUM_OTHERS') || AgentHttp::readScopeUnrestricted();
    }

    /** @return list<int> */
    public static function allowedTypes(): array
    {
        return self::TYPES;
    }

    /**
     * @param mixed $types
     * @return list<int>
     */
    private static function cleanTypes($types): array
    {
        $out = [];
        foreach ((array)$types as $t) {
            $n = (int)$t;
            if (in_array($n, self::TYPES, true) && !in_array($n, $out, true)) {
                $out[] = $n;
            }
        }
        return $out !== [] ? $out : self::TYPES;
    }

    /**
     * Agent JSON update = patch: omitted fields keep the stored row (checkboxes included).
     *
     * @param array<string,mixed> $post
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function patchPost(array $post, array $row): array
    {
        foreach (['user_id', 'id_type', 'dt_start', 'dt_end', 'descr', 'direction', 'days_paid', 'days_unpaid'] as $k) {
            if (!array_key_exists($k, $post) || $post[$k] === null || $post[$k] === '') {
                $post[$k] = (string)($row[$k] ?? '');
            }
        }
        foreach (['show_user', 'sign_req'] as $k) {
            if (!array_key_exists($k, $post)) {
                $post[$k] = !empty($row[$k]) ? '1' : '';
            }
        }
        return $post;
    }

    /**
     * Restrict bulk ids to the actor's own rows when CAN_SEE_SUM_OTHERS is off.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public static function scopeOwnedIds(array $ids): array
    {
        $ids = self::sanitizeIds($ids);
        if ($ids === [] || self::canSeeOthers() || !Database::tableExists('base_vacations')) {
            return $ids;
        }
        $uid = Auth::userId();
        if ($uid < 1) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            "SELECT ID FROM base_vacations WHERE ID IN ($ph) AND ID_USER = ?"
        );
        $st->execute(array_merge($ids, [$uid]));
        $allowed = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $allowed[] = (int)$id;
        }
        return $allowed;
    }

    /**
     * Build SQL WHERE clause + params for list/facets/schedule queries.
     * $exclude can be 'user_id', 'year' (also skips month), or 'month'.
     *
     * @param array<string,mixed> $opts
     * @return array{0:string,1:list<mixed>}
     */
    private static function buildWhere(array $opts, string $exclude = ''): array
    {
        $where = ['1=1'];
        $params = [];

        $scopeUser = (int)($opts['scope_user_id'] ?? 0);
        if ($scopeUser > 0) {
            $where[] = 'v.ID_USER = ?';
            $params[] = $scopeUser;
        }
        if (!empty($opts['show_user_only'])) {
            $where[] = 'v.SHOW_USER = 1';
        }

        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(v.DESCR LIKE ? OR CAST(v.ID AS CHAR) = ?)';
            $params[] = '%' . $q . '%';
            $params[] = $q;
        }
        if ($exclude !== 'user_id') {
            $userId = (int)($opts['user_id'] ?? 0);
            if ($userId > 0) {
                $where[] = 'v.ID_USER = ?';
                $params[] = $userId;
            }
        }
        $sign = (int)($opts['sign'] ?? 0);
        if ($sign === 1) {
            $where[] = 'v.SIGN_REQ = 1 AND v.ID_USER_SIGN = 0';
        } elseif ($sign === 2) {
            $where[] = 'v.SIGN_REQ = 1 AND v.ID_USER_SIGN > 0';
        }
        $types = self::cleanTypes($opts['types'] ?? self::TYPES);
        $idType = (int)($opts['id_type'] ?? 0);
        if (in_array($idType, $types, true)) {
            $where[] = 'v.ID_TYPE = ?';
            $params[] = $idType;
        } else {
            $where[] = 'v.ID_TYPE IN (' . implode(',', $types) . ')';
        }
        $direction = (int)($opts['direction'] ?? 0);
        if ($direction === 1) {
            $where[] = 'v.DIRECTION = 1';
        } elseif ($direction === -1) {
            $where[] = 'v.DIRECTION = -1';
        }

        if ($exclude !== 'year') {
            $yearRaw = $opts['year'] ?? '';
            $monthRaw = $exclude === 'month' ? '' : ($opts['month'] ?? '');
            $year = (is_numeric($yearRaw) && (int)$yearRaw > 0) ? (int)$yearRaw : 0;
            $month = (is_numeric($monthRaw) && (int)$monthRaw >= 1 && (int)$monthRaw <= 12) ? (int)$monthRaw : 0;
            if ($year > 0) {
                if ($month > 0) {
                    $tStart = mktime(0, 0, 0, $month, 1, $year) ?: 0;
                    $tEnd = mktime(0, 0, 0, $month + 1, 1, $year) ?: 0;
                } else {
                    $tStart = mktime(0, 0, 0, 1, 1, $year) ?: 0;
                    $tEnd = mktime(0, 0, 0, 1, 1, $year + 1) ?: 0;
                }
                if ($tStart > 0 && $tEnd > $tStart) {
                    // Overlap: start or end falls inside selected window (oper semantics).
                    $where[] = '((v.DT_START >= ? AND v.DT_START < ?) OR (v.DT_END >= ? AND v.DT_END < ?))';
                    $params[] = $tStart;
                    $params[] = $tEnd;
                    $params[] = $tStart;
                    $params[] = $tEnd;
                }
            }
        }

        return [implode(' AND ', $where), $params];
    }

    /**
     * @param array{
     *   q?:string,user_id?:int,sign?:int,id_type?:int,direction?:int,
     *   year?:int|string,month?:int|string,show_user_only?:bool,
     *   order?:string,limit?:int,offset?:int,scope_user_id?:int
     * } $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_vacations')) {
            return ['items' => [], 'total' => 0];
        }
        $pdo = Database::pdo();
        [$sqlWhere, $params] = self::buildWhere($opts);
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_vacations v WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = 'v.DT_START DESC, v.ID DESC';
        }
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = "SELECT v.ID AS id, v.ID_OPERATOR AS operator_id, v.ID_USER AS user_id,
                       v.ID_USER_SIGN AS user_sign, v.SIGN_REQ AS sign_req,
                       v.DT_CREATE AS dt_create, v.DT_START AS dt_start, v.DT_END AS dt_end,
                       v.DESCR AS descr, v.DAYS_LONG AS days_long,
                       v.DAYS_PAID_AMOUNT AS days_paid, v.DAYS_UNPAID_AMOUNT AS days_unpaid,
                       v.ID_TYPE AS id_type, v.DIRECTION AS direction, v.SHOW_USER AS show_user
                FROM base_vacations v
                WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = self::castRow($row);
        }
        return ['items' => $items, 'total' => $total];
    }

    /**
     * Live (faceted) filter options: each selector is constrained by all OTHER active filters,
     * while always preserving the currently selected value so saved URL filters keep working.
     *
     * @param array<string,mixed> $opts
     * @return array{user_ids:list<int>,years:list<int>,months:list<int>}
     */
    public static function filterFacets(array $opts = []): array
    {
        $selYear = (is_numeric($opts['year'] ?? '') && (int)$opts['year'] > 0) ? (int)$opts['year'] : 0;
        $selMonth = (is_numeric($opts['month'] ?? '') && (int)$opts['month'] >= 1 && (int)$opts['month'] <= 12)
            ? (int)$opts['month']
            : 0;
        if (!Database::tableExists('base_vacations')) {
            return [
                'user_ids' => [],
                'years' => $selYear > 0 ? [$selYear] : [],
                'months' => $selMonth > 0 ? [$selMonth] : [],
            ];
        }
        $pdo = Database::pdo();

        // 1. Available staff ids (all filters except user_id)
        [$wUser, $pUser] = self::buildWhere($opts, 'user_id');
        $stU = $pdo->prepare("SELECT DISTINCT v.ID_USER FROM base_vacations v WHERE $wUser AND v.ID_USER > 0");
        $stU->execute($pUser);
        $userIds = array_values(array_map('intval', $stU->fetchAll(PDO::FETCH_COLUMN) ?: []));

        // 2. Available years (all filters except year/month)
        [$wYear, $pYear] = self::buildWhere($opts, 'year');
        $stY = $pdo->prepare(
            "SELECT DISTINCT
                YEAR(FROM_UNIXTIME(v.DT_START)) AS y1,
                YEAR(FROM_UNIXTIME(v.DT_END)) AS y2
             FROM base_vacations v
             WHERE $wYear AND v.DT_START > 0"
        );
        $stY->execute($pYear);
        $yearSet = [];
        foreach ($stY->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            foreach (['y1', 'y2'] as $k) {
                $y = (int)($r[$k] ?? 0);
                if ($y >= 1970 && $y <= 2100) {
                    $yearSet[$y] = true;
                }
            }
        }
        if ($selYear > 0) {
            $yearSet[$selYear] = true;
        }
        $years = array_keys($yearSet);
        rsort($years);

        // 3. Available months (all filters except month)
        [$wMonth, $pMonth] = self::buildWhere($opts, 'month');
        $stM = $pdo->prepare(
            "SELECT DISTINCT
                YEAR(FROM_UNIXTIME(v.DT_START)) AS y1,
                MONTH(FROM_UNIXTIME(v.DT_START)) AS m1,
                YEAR(FROM_UNIXTIME(v.DT_END)) AS y2,
                MONTH(FROM_UNIXTIME(v.DT_END)) AS m2
             FROM base_vacations v
             WHERE $wMonth AND v.DT_START > 0"
        );
        $stM->execute($pMonth);
        $monthSet = [];
        foreach ($stM->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $y1 = (int)($r['y1'] ?? 0);
            $m1 = (int)($r['m1'] ?? 0);
            $y2 = (int)($r['y2'] ?? 0);
            $m2 = (int)($r['m2'] ?? 0);
            if ($m1 >= 1 && $m1 <= 12 && ($selYear === 0 || $y1 === $selYear)) {
                $monthSet[$m1] = true;
            }
            if ($m2 >= 1 && $m2 <= 12 && ($selYear === 0 || $y2 === $selYear)) {
                $monthSet[$m2] = true;
            }
        }
        if ($selMonth > 0) {
            $monthSet[$selMonth] = true;
        }
        $months = array_keys($monthSet);
        sort($months);

        return [
            'user_ids' => $userIds,
            'years' => $years,
            'months' => $months,
        ];
    }

    /**
     * Active team staff IDs: enabled, not marked NOT_IN_TEAM, not IS_HIDDEN.
     *
     * @return list<int>
     */
    public static function activeTeamUserIds(): array
    {
        if (!Database::tableExists('base_users')) {
            return [];
        }
        $where = ["enabled = '1'"];
        if (Database::columnExists('base_users', 'NOT_IN_TEAM')) {
            $where[] = 'COALESCE(NOT_IN_TEAM, 0) = 0';
        }
        if (Database::columnExists('base_users', 'IS_HIDDEN')) {
            $where[] = 'COALESCE(IS_HIDDEN, 0) = 0';
        }
        $sql = 'SELECT id FROM base_users WHERE ' . implode(' AND ', $where) . ' ORDER BY id ASC';
        $rows = Database::pdo()->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: [];
        return array_values(array_map('intval', $rows));
    }

    /**
     * Unpaid leave days taken in the given year (ID_TYPE = 2).
     */
    public static function unpaidDaysForYear(int $userId, int $year): int
    {
        if ($userId < 1 || $year < 1 || !Database::tableExists('base_vacations')) {
            return 0;
        }
        $from = (int)mktime(0, 0, 0, 1, 1, $year);
        $to = (int)mktime(0, 0, 0, 1, 1, $year + 1);
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(SUM(-CAST(DIRECTION AS SIGNED) * CAST(DAYS_LONG AS SIGNED)), 0) FROM base_vacations
             WHERE ID_USER = ? AND ID_TYPE = 2 AND DT_START >= ? AND DT_START < ?'
        );
        $st->execute([$userId, $from, $to]);
        return max(0, (int)$st->fetchColumn());
    }

    /**
     * All rows matching the active filters for the year schedule table (no pagination).
     *
     * @param array<string,mixed> $opts
     * @return list<array<string,mixed>>
     */
    public static function scheduleForYear(array $opts): array
    {
        $year = (is_numeric($opts['year'] ?? '') && (int)$opts['year'] > 0) ? (int)$opts['year'] : 0;
        if ($year < 1) {
            return [];
        }
        $opts['limit'] = 0;
        $opts['offset'] = 0;
        $opts['order'] = 'v.DT_START ASC, v.ID ASC';
        return self::list($opts)['items'];
    }

    /**
     * Build a safe redirect URL back to /vacations preserving active list filters.
     *
     * @param array<string,string|int> $extra
     */
    public static function returnUrl(string $raw, array $extra = []): string
    {
        $raw = trim($raw);
        $base = '/vacations';
        $query = [];
        if ($raw !== '' && strpos($raw, "\r") === false && strpos($raw, "\n") === false
            && str_starts_with($raw, '/vacations') && !str_starts_with($raw, '//')) {
            $parts = parse_url($raw);
            if (is_array($parts) && ($parts['path'] ?? '') === '/vacations') {
                if (!empty($parts['query'])) {
                    parse_str($parts['query'], $query);
                }
            }
        }
        foreach (['signed', 'withdrawn', 'booked', 'denied'] as $flashKey) {
            unset($query[$flashKey]);
        }
        foreach ($extra as $k => $v) {
            $query[$k] = $v;
        }
        return $query !== [] ? ($base . '?' . http_build_query($query)) : $base;
    }

    /**
     * Vacations whose DT_START falls in [fromTs, toTs).
     *
     * @param array{types?:list<int>,show_user_only?:bool,limit?:int} $opts
     * @return list<array<string,mixed>>
     */
    public static function listStartingBetween(int $fromTs, int $toTs, array $opts = []): array
    {
        if ($fromTs < 1 || $toTs <= $fromTs || !Database::tableExists('base_vacations')) {
            return [];
        }
        $where = ['v.DT_START >= ?', 'v.DT_START < ?'];
        $params = [$fromTs, $toTs];

        if (!empty($opts['show_user_only'])) {
            $where[] = 'v.SHOW_USER = 1';
        }
        $clean = self::cleanTypes($opts['types'] ?? self::TYPES);
        $where[] = 'v.ID_TYPE IN (' . implode(',', $clean) . ')';

        $sqlWhere = implode(' AND ', $where);
        $limit = max(0, min(500, (int)($opts['limit'] ?? 200)));
        $sql = "SELECT v.ID AS id, v.ID_OPERATOR AS operator_id, v.ID_USER AS user_id,
                       v.ID_USER_SIGN AS user_sign, v.SIGN_REQ AS sign_req,
                       v.DT_CREATE AS dt_create, v.DT_START AS dt_start, v.DT_END AS dt_end,
                       v.DESCR AS descr, v.DAYS_LONG AS days_long,
                       v.DAYS_PAID_AMOUNT AS days_paid, v.DAYS_UNPAID_AMOUNT AS days_unpaid,
                       v.ID_TYPE AS id_type, v.DIRECTION AS direction, v.SHOW_USER AS show_user
                FROM base_vacations v
                WHERE $sqlWhere
                ORDER BY v.DT_START ASC, v.ID ASC";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = self::castRow($row);
        }
        return $items;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_vacations')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_OPERATOR AS operator_id, ID_USER AS user_id,
                    ID_USER_SIGN AS user_sign, SIGN_REQ AS sign_req,
                    DT_CREATE AS dt_create, DT_START AS dt_start, DT_END AS dt_end,
                    DESCR AS descr, DAYS_LONG AS days_long,
                    DAYS_PAID_AMOUNT AS days_paid, DAYS_UNPAID_AMOUNT AS days_unpaid,
                    ID_TYPE AS id_type, DIRECTION AS direction, SHOW_USER AS show_user
             FROM base_vacations WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? self::castRow($row) : null;
    }

    /**
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function dataFromPost(array $post, ?array $existing = null): array
    {
        $userId = (int)($post['user_id'] ?? 0);
        if ($userId < 1) {
            throw new InvalidArgumentException(t('vacations.err.user_required'));
        }
        $idType = (int)($post['id_type'] ?? 1);
        if (!in_array($idType, self::TYPES, true)) {
            throw new InvalidArgumentException(t('vacations.err.type'));
        }
        $dtStart = self::parseDate((string)($post['dt_start'] ?? ''));
        $dtEnd = self::parseDate((string)($post['dt_end'] ?? ''));
        if ($dtStart < 1 || $dtEnd < 1 || $dtEnd < $dtStart) {
            throw new InvalidArgumentException(t('vacations.err.dates'));
        }
        $daysLong = (int)round(($dtEnd - $dtStart) / 86400) + 1;
        $direction = (int)($post['direction'] ?? 0);
        if (!in_array($direction, [-1, 0, 1], true)) {
            $direction = 0;
        }
        $showUser = !empty($post['show_user']) ? 1 : 0;
        $signReq = !empty($post['sign_req']) ? 1 : 0;
        if ($signReq && !$showUser) {
            throw new InvalidArgumentException(t('vacations.err.sign_show'));
        }

        $daysPaid = (int)($post['days_paid'] ?? 0);
        $daysUnpaid = (int)($post['days_unpaid'] ?? 0);
        if ($idType === 1) {
            $daysPaid = $daysLong;
            $daysUnpaid = 0;
            if ($direction === 0) {
                $direction = -1;
            }
        } elseif ($idType === 2) {
            $daysPaid = 0;
            $daysUnpaid = $daysLong;
            if ($direction === 0) {
                $direction = -1;
            }
        }

        $excludeId = (int)($existing['id'] ?? 0);
        if (self::hasOverlap($userId, $idType, $dtStart, $dtEnd, $excludeId)) {
            throw new InvalidArgumentException(t('vacations.err.overlap'));
        }

        $userSign = (int)($existing['user_sign'] ?? 0);
        if (!empty($post['sign_self']) && Auth::userId() === $userId && $signReq && $userSign < 1) {
            $userSign = time();
        }

        return [
            'operator_id' => $existing ? (int)$existing['operator_id'] : Auth::userId(),
            'user_id' => $userId,
            'user_sign' => $userSign,
            'sign_req' => $signReq,
            'dt_create' => $existing ? (int)$existing['dt_create'] : time(),
            'dt_start' => $dtStart,
            'dt_end' => $dtEnd,
            'descr' => trim((string)($post['descr'] ?? '')),
            'days_long' => max(0, $daysLong),
            'days_paid' => max(0, $daysPaid),
            'days_unpaid' => max(0, $daysUnpaid),
            'id_type' => $idType,
            'direction' => $direction,
            'show_user' => $showUser,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $st = Database::pdo()->prepare(
            'INSERT INTO base_vacations
             (ID_OPERATOR, ID_USER, ID_USER_SIGN, SIGN_REQ, DT_CREATE, DT_START, DT_END,
              DESCR, DAYS_LONG, DAYS_PAID_AMOUNT, DAYS_UNPAID_AMOUNT, ID_TYPE, DIRECTION, SHOW_USER)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $data['operator_id'],
            $data['user_id'],
            $data['user_sign'],
            $data['sign_req'],
            $data['dt_create'],
            $data['dt_start'],
            $data['dt_end'],
            $data['descr'],
            $data['days_long'],
            $data['days_paid'],
            $data['days_unpaid'],
            $data['id_type'],
            $data['direction'],
            $data['show_user'],
        ]);
        return (int)Database::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid vacation id');
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_vacations SET
             ID_USER = ?, ID_USER_SIGN = ?, SIGN_REQ = ?, DT_START = ?, DT_END = ?,
             DESCR = ?, DAYS_LONG = ?, DAYS_PAID_AMOUNT = ?, DAYS_UNPAID_AMOUNT = ?,
             ID_TYPE = ?, DIRECTION = ?, SHOW_USER = ?
             WHERE ID = ?'
        );
        $st->execute([
            $data['user_id'],
            $data['user_sign'],
            $data['sign_req'],
            $data['dt_start'],
            $data['dt_end'],
            $data['descr'],
            $data['days_long'],
            $data['days_paid'],
            $data['days_unpaid'],
            $data['id_type'],
            $data['direction'],
            $data['show_user'],
            $id,
        ]);
    }

    /**
     * @param list<int> $ids
     * @return int
     */
    public static function deleteByIds(array $ids): int
    {
        $ids = self::scopeOwnedIds($ids);
        if ($ids === [] || !Database::tableExists('base_vacations')) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "DELETE FROM base_vacations WHERE ID IN ($placeholders)";
        if (!self::canSeeOthers()) {
            // Staff may only withdraw their own unsigned leave request (paid or unpaid).
            $sql .= ' AND ID_TYPE IN (1,2) AND SIGN_REQ = 1 AND ID_USER_SIGN = 0';
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($ids);
        return $st->rowCount();
    }

    /** Whether the current staff member may withdraw this row (own, unsigned, paid or unpaid request). */
    public static function canWithdraw(array $row): bool
    {
        return (int)($row['user_id'] ?? 0) === Auth::userId()
            && Auth::userId() > 0
            && in_array((int)($row['id_type'] ?? 0), [1, 2], true)
            && (int)($row['sign_req'] ?? 0) === 1
            && (int)($row['user_sign'] ?? 0) < 1;
    }

    /** Withdraw (delete) own unsigned request; managers use delete. */
    public static function withdraw(int $id): bool
    {
        $row = self::find($id);
        if (!$row || !self::canWithdraw($row)) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'DELETE FROM base_vacations WHERE ID = ? AND ID_USER = ? AND ID_TYPE IN (1,2)
             AND SIGN_REQ = 1 AND ID_USER_SIGN = 0'
        );
        $st->execute([$id, Auth::userId()]);
        return $st->rowCount() > 0;
    }

    /**
     * @param list<int> $ids
     * @return int
     */
    public static function signByIds(array $ids): int
    {
        $ids = self::scopeOwnedIds($ids);
        if ($ids === [] || !Database::tableExists('base_vacations')) {
            return 0;
        }
        if (Auth::userId() < 1) {
            return 0;
        }
        // Shared table with oper: ID_USER_SIGN holds the signing unix time.
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([time()], $ids);
        $st = Database::pdo()->prepare(
            "UPDATE base_vacations SET ID_USER_SIGN = ?
             WHERE ID IN ($placeholders) AND SIGN_REQ = 1 AND ID_USER_SIGN = 0"
        );
        $st->execute($params);
        return $st->rowCount();
    }

    /**
     * Role (status) id per enabled staff member. Colleagues = same role (oper: name_enabled).
     *
     * @return array<int,int>
     */
    public static function roleMap(): array
    {
        if (self::$roleMap === null) {
            self::$roleMap = [];
            foreach (UsersRepository::listEnabledStaff() as $u) {
                self::$roleMap[(int)$u['id']] = (int)$u['status_id'];
            }
        }
        return self::$roleMap;
    }

    /**
     * Staff who share a role with $userId (includes $userId).
     *
     * @return list<int>
     */
    public static function colleagueIds(int $userId): array
    {
        $map = self::roleMap();
        if (!isset($map[$userId])) {
            return [$userId];
        }
        $role = $map[$userId];
        $out = [];
        foreach ($map as $uid => $r) {
            if ($r === $role) {
                $out[] = (int)$uid;
            }
        }
        return $out;
    }

    /**
     * Paid-leave rows of same-role colleagues that overlap each given row (one query).
     *
     * @param list<array<string,mixed>> $rows
     * @return array<int,list<array<string,mixed>>> row id => overlapping rows
     */
    public static function intersectionsFor(array $rows): array
    {
        $paid = [];
        foreach ($rows as $r) {
            if ((int)$r['id_type'] === 1 && (int)$r['dt_start'] > 0) {
                $paid[] = $r;
            }
        }
        if ($paid === [] || !Database::tableExists('base_vacations')) {
            return [];
        }
        $from = min(array_map(static function (array $r): int {
            return (int)$r['dt_start'];
        }, $paid));
        $to = max(array_map(static function (array $r): int {
            return (int)$r['dt_end'];
        }, $paid));
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_USER AS user_id, DT_START AS dt_start, DT_END AS dt_end
             FROM base_vacations WHERE ID_TYPE = 1 AND DT_START <= ? AND DT_END >= ?'
        );
        $st->execute([$to, $from]);
        $pool = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
            $pool[] = [
                'id' => (int)$p['id'],
                'user_id' => (int)$p['user_id'],
                'dt_start' => (int)$p['dt_start'],
                'dt_end' => (int)$p['dt_end'],
            ];
        }
        $map = self::roleMap();
        $out = [];
        foreach ($paid as $r) {
            $role = $map[(int)$r['user_id']] ?? null;
            $hits = [];
            foreach ($pool as $p) {
                if ($p['id'] === (int)$r['id']
                    || $p['dt_start'] > (int)$r['dt_end'] || $p['dt_end'] < (int)$r['dt_start']
                    || !isset($map[$p['user_id']]) || $map[$p['user_id']] !== $role
                ) {
                    continue;
                }
                $hits[] = $p;
            }
            if ($hits !== []) {
                $out[(int)$r['id']] = $hits;
            }
        }
        return $out;
    }

    /**
     * Remaining paid days of the year: limit + sum(direction * days) of paid rows starting in that year.
     */
    public static function leaveLeft(int $userId, int $year, int $limit): int
    {
        if ($userId < 1 || $year < 1 || !Database::tableExists('base_vacations')) {
            return $limit;
        }
        $from = (int)mktime(0, 0, 0, 1, 1, $year);
        $to = (int)mktime(0, 0, 0, 1, 1, $year + 1);
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(SUM(CAST(DIRECTION AS SIGNED) * CAST(DAYS_LONG AS SIGNED)), 0) FROM base_vacations
             WHERE ID_USER = ? AND ID_TYPE = 1 AND DT_START >= ? AND DT_START < ?'
        );
        $st->execute([$userId, $from, $to]);
        return $limit + (int)$st->fetchColumn();
    }

    /**
     * Annual balance for display/agents; null when no staff member is in focus.
     *
     * @return array{user_id:int,year:int,limit:int,planned:int,left:int}|null
     */
    public static function balanceFor(int $userId, int $year = 0): ?array
    {
        if ($userId < 1) {
            return null;
        }
        $year = $year > 0 ? $year : (int)date('Y');
        $limit = VacationsConfig::annualLimit();
        $left = self::leaveLeft($userId, $year, $limit);
        return [
            'user_id' => $userId,
            'year' => $year,
            'limit' => $limit,
            'planned' => $limit - $left,
            'left' => max(0, $left),
        ];
    }

    /**
     * Paid leave rows covering any day in [fromTs, toTs).
     *
     * @return list<array{id:int,user_id:int,dt_start:int,dt_end:int,show_user:int}>
     */
    public static function onLeaveBetween(int $fromTs, int $toTs, ?int $onlyUserId = null, bool $includeHidden = false): array
    {
        if ($fromTs < 1 || $toTs <= $fromTs || !Database::tableExists('base_vacations')) {
            return [];
        }
        $sql = 'SELECT ID AS id, ID_USER AS user_id, DT_START AS dt_start, DT_END AS dt_end, SHOW_USER AS show_user
                FROM base_vacations WHERE ID_TYPE = 1 AND DT_START < ? AND DT_END >= ?';
        $params = [$toTs, $fromTs];
        if ($onlyUserId !== null && $onlyUserId > 0) {
            $sql .= ' AND ID_USER = ?';
            $params[] = $onlyUserId;
        }
        if (!$includeHidden) {
            $sql .= ' AND SHOW_USER = 1';
        }
        $sql .= ' ORDER BY DT_START ASC, ID ASC LIMIT 500';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[] = [
                'id' => (int)$r['id'],
                'user_id' => (int)$r['user_id'],
                'dt_start' => (int)$r['dt_start'],
                'dt_end' => (int)$r['dt_end'],
                'show_user' => (int)$r['show_user'],
            ];
        }
        return $out;
    }

    public static function hasOverlapFor(int $userId, int $idType, int $dtStart, int $dtEnd): bool
    {
        return self::hasOverlap($userId, $idType, $dtStart, $dtEnd, 0);
    }

    /** Overlap with any leave kind of the user (an unpaid request must not sit on paid leave). */
    public static function hasOverlapAnyType(int $userId, int $dtStart, int $dtEnd): bool
    {
        foreach (self::TYPES as $type) {
            if (self::hasOverlap($userId, $type, $dtStart, $dtEnd, 0)) {
                return true;
            }
        }
        return false;
    }

    /** Unpaid leave request from the wizard: any length, no balance impact, awaits signature. */
    public static function createUnpaidRequest(int $userId, int $dtStart, int $dtEnd, int $operatorId): int
    {
        $days = max(1, (int)round(($dtEnd - $dtStart) / 86400) + 1);
        return self::create([
            'operator_id' => $operatorId,
            'user_id' => $userId,
            'user_sign' => 0,
            'sign_req' => 1,
            'dt_create' => time(),
            'dt_start' => $dtStart,
            'dt_end' => $dtEnd,
            'descr' => t('vacations.wizard.unpaid_descr'),
            'days_long' => $days,
            'days_paid' => 0,
            'days_unpaid' => $days,
            'id_type' => 2,
            'direction' => -1,
            'show_user' => 1,
        ]);
    }

    /** Create a request from staff/wizard (paid, awaiting signature). */
    public static function createRequest(int $userId, int $dtStart, int $dtEnd, int $operatorId): int
    {
        $days = (int)round(($dtEnd - $dtStart) / 86400) + 1;
        return self::create([
            'operator_id' => $operatorId,
            'user_id' => $userId,
            'user_sign' => 0,
            'sign_req' => 1,
            'dt_create' => time(),
            'dt_start' => $dtStart,
            'dt_end' => $dtEnd,
            'descr' => t('vacations.wizard.request_descr'),
            'days_long' => max(1, $days),
            'days_paid' => max(1, $days),
            'days_unpaid' => 0,
            'id_type' => 1,
            'direction' => -1,
            'show_user' => 1,
        ]);
    }

    public static function typeLabel(int $type): string
    {
        $key = 'vacations.type.' . $type;
        $label = t($key);
        return $label !== $key ? $label : ('#' . $type);
    }

    public static function directionLabel(int $dir): string
    {
        $key = 'vacations.dir.' . $dir;
        $label = t($key);
        return $label !== $key ? $label : (string)$dir;
    }

    public static function signLabel(array $row): string
    {
        if ((int)($row['sign_req'] ?? 0) < 1) {
            return t('vacations.sign.none');
        }
        return (int)($row['user_sign'] ?? 0) > 0
            ? t('vacations.sign.done')
            : t('vacations.sign.pending');
    }

    /** Count unsigned vacation rows awaiting signature. */
    public static function countPendingSign(?int $userId = null): int
    {
        if (!Database::tableExists('base_vacations')) {
            return 0;
        }
        $sql = 'SELECT COUNT(*) FROM base_vacations WHERE SIGN_REQ = 1 AND ID_USER_SIGN = 0'
            . ' AND ID_TYPE IN (' . implode(',', self::TYPES) . ')';
        $params = [];
        if ($userId !== null && $userId > 0) {
            $sql .= ' AND ID_USER = ?';
            $params[] = $userId;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    }

    /**
     * Topbar notice chips (oper НП-О / П-О).
     *
     * @return list<array{short:string,href:string,title:string,tone:string}>
     */
    public static function noticesForUser(int $uid): array
    {
        if ($uid < 1 || !Auth::can('vacations.view')) {
            return [];
        }
        $out = [];
        if (self::canSeeOthers()) {
            $n = self::countPendingSign(null);
            if ($n > 0) {
                $out[] = [
                    'short' => t('vacations.notice.unsigned_short', ['n' => $n]),
                    'href' => '/vacations?sign=1',
                    'title' => t('vacations.notice.unsigned_title'),
                    'tone' => 'warn',
                ];
            }
        } else {
            $n = self::countPendingSign($uid);
            if ($n > 0) {
                $out[] = [
                    'short' => t('vacations.notice.sign_mine_short', ['n' => $n]),
                    'href' => '/vacations?sign=1',
                    'title' => t('vacations.notice.sign_mine_title'),
                    'tone' => 'warn',
                ];
            }
        }
        return $out;
    }

    /** Years for filter select (current+1 down 10 years), like oper. @return list<int> */
    public static function yearOptions(): array
    {
        $y = (int)date('Y') + 1;
        $out = [];
        for ($i = 0; $i < 10; $i++) {
            $out[] = $y - $i;
        }
        return $out;
    }

    private static function hasOverlap(int $userId, int $idType, int $dtStart, int $dtEnd, int $excludeId): bool
    {
        $sql = 'SELECT COUNT(*) FROM base_vacations
                WHERE ID_USER = ? AND ID_TYPE = ?
                  AND DT_START <= ? AND DT_END >= ?';
        $params = [$userId, $idType, $dtEnd, $dtStart];
        if ($excludeId > 0) {
            $sql .= ' AND ID <> ?';
            $params[] = $excludeId;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn() > 0;
    }

    private static function parseDate(string $raw): int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return 0;
        }
        if (ctype_digit($raw)) {
            return (int)$raw;
        }
        $ts = strtotime($raw . ' 00:00:00');
        return $ts !== false ? $ts : 0;
    }

    /** @param array<string,mixed> $row */
    private static function castRow(array $row): array
    {
        foreach (['id', 'operator_id', 'user_id', 'user_sign', 'sign_req', 'dt_create', 'dt_start', 'dt_end',
            'days_long', 'days_paid', 'days_unpaid', 'id_type', 'direction', 'show_user'] as $k) {
            $row[$k] = (int)($row[$k] ?? 0);
        }
        $row['descr'] = (string)($row['descr'] ?? '');
        return $row;
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function sanitizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
    }
}
