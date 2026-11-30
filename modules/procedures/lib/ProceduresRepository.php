<?php
declare(strict_types=1);

final class ProceduresRepository
{
    /** @var array<string,array<string,mixed>> */
    private static $dayColumnStatsCache = [];

    /** @var array<int,array{current:float,last_year:float,pct:float,is_today:bool}> */
    private static $monthYoYCache = [];

    private static function hasBranchCol(): bool
    {
        return class_exists('BranchesSchema', false) && BranchesSchema::hasBranchColumn('base_procedures');
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'p.ID',
            'dtstart' => 'p.DTSTART',
            'dtend' => 'p.DTEND',
            'type' => 'p.TYPE',
            'summ' => 'p.SUMM',
            'enabled' => 'p.ENABLED',
        ];
    }

    public static function tsToLocal(int $ts): string
    {
        if ($ts <= 0) {
            return '';
        }
        return date('Y-m-d\TH:i', $ts);
    }

    /** Safe return URL (same-origin); fallback when missing/invalid. */
    public static function sanitizeReturnUrl(?string $raw): string
    {
        $safe = NavContext::sanitize($raw);
        if ($safe === '') {
            return '/procedures';
        }
        NavContext::setReturnUrl($safe);
        return $safe;
    }

    public static function localToTs(string $raw): int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return 0;
        }
        $ts = strtotime($raw);
        return $ts !== false ? (int)$ts : 0;
    }

    /** Directors/admins see all; masseurs and other staff — only own operator/admin rows. */
    public static function canViewAll(): bool
    {
        return Auth::capability('SUPERADMIN_ACCESS')
            || Auth::capability('SHOW_ADMINISTRATOR_DATA');
    }

    /** @param array<string,mixed> $row */
    public static function canViewRow(array $row): bool
    {
        if (self::canViewAll()) {
            return true;
        }
        $uid = Auth::userId();
        if ($uid < 1) {
            return false;
        }
        return (int)($row['id_operator'] ?? 0) === $uid
            || (int)($row['id_admin'] ?? 0) === $uid;
    }

    /**
     * @param list<string> $where
     * @param list<mixed> $params
     */
    public static function applyViewerScope(array &$where, array &$params, string $alias = 'p'): void
    {
        if (self::canViewAll()) {
            return;
        }
        $uid = Auth::userId();
        $a = $alias !== '' ? $alias . '.' : '';
        $where[] = '(' . $a . 'ID_OPERATOR = ? OR ' . $a . 'ID_ADMIN = ?)';
        $params[] = $uid;
        $params[] = $uid;
    }

    /**
     * @param array{
     *   q?:string,
     *   enabled?:string|null,
     *   type?:int|null,
     *   date_from?:string,
     *   date_to?:string,
     *   id_user?:int|null,
     *   id_good?:int|null,
     *   id_admin?:int|null,
     *   id_operator?:int|null,
     *   restored?:string|null,
     *   order?:string,
     *   limit?:int,
     *   offset?:int,
     *   skip_viewer_scope?:bool
     * } $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_procedures')) {
            return ['items' => [], 'total' => 0];
        }
        $pdo = Database::pdo();
        $where = ['1=1'];
        $params = [];

        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(p.NOTICE LIKE ? OR p.TOKEN LIKE ? OR CAST(p.ID AS CHAR) = ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $q;
        }
        if (array_key_exists('enabled', $opts) && $opts['enabled'] !== null && $opts['enabled'] !== '') {
            $where[] = 'p.ENABLED = ?';
            $params[] = (int)$opts['enabled'];
        }
        if (array_key_exists('restored', $opts) && $opts['restored'] !== null && $opts['restored'] !== '') {
            $where[] = 'p.RESTORED = ?';
            $params[] = (int)$opts['restored'];
        }
        $typeId = (int)($opts['type'] ?? 0);
        if ($typeId > 0) {
            $where[] = 'p.TYPE = ?';
            $params[] = $typeId;
        }
        $dateFrom = trim((string)($opts['date_from'] ?? ''));
        if ($dateFrom !== '') {
            $ts = strtotime($dateFrom . ' 00:00:00');
            if ($ts !== false) {
                $where[] = 'p.DTSTART >= ?';
                $params[] = (int)$ts;
            }
        }
        $dateTo = trim((string)($opts['date_to'] ?? ''));
        if ($dateTo !== '') {
            $ts = strtotime($dateTo . ' 23:59:59');
            if ($ts !== false) {
                $where[] = 'p.DTSTART <= ?';
                $params[] = (int)$ts;
            }
        }
        $idUser = (int)($opts['id_user'] ?? 0);
        if ($idUser > 0) {
            $where[] = 'p.ID_USER = ?';
            $params[] = $idUser;
        }
        $idGood = (int)($opts['id_good'] ?? 0);
        if ($idGood > 0) {
            $where[] = 'p.ID_GOOD = ?';
            $params[] = $idGood;
        }
        $idAdmin = (int)($opts['id_admin'] ?? 0);
        if ($idAdmin > 0) {
            $where[] = 'p.ID_ADMIN = ?';
            $params[] = $idAdmin;
        }
        $idOperator = (int)($opts['id_operator'] ?? 0);
        if ($idOperator > 0) {
            $where[] = 'p.ID_OPERATOR = ?';
            $params[] = $idOperator;
        }
        // Public floor /t must see client history without admin session ACL.
        $hasBranch = self::hasBranchCol();
        if (empty($opts['skip_viewer_scope'])) {
            self::applyViewerScope($where, $params, 'p');
            if ($hasBranch && class_exists('BranchContext', false) && BranchContext::isActive()) {
                $reqBranch = array_key_exists('branch_id', $opts) && $opts['branch_id'] !== null
                    ? (int)$opts['branch_id']
                    : null;
                $bf = BranchContext::sqlFilter('p.ID_BRANCH', $reqBranch, false);
                if ($bf['sql'] !== '') {
                    $where[] = $bf['sql'];
                    foreach ($bf['params'] as $bp) {
                        $params[] = $bp;
                    }
                }
            }
        } elseif ($hasBranch && array_key_exists('branch_id', $opts) && (int)$opts['branch_id'] > 0) {
            $where[] = 'p.ID_BRANCH = ?';
            $params[] = (int)$opts['branch_id'];
        }

        $sqlWhere = implode(' AND ', $where);
        $total = 0;
        if (empty($opts['skip_total'])) {
            $stc = $pdo->prepare("SELECT COUNT(*) FROM base_procedures p WHERE $sqlWhere");
            $stc->execute($params);
            $total = (int)$stc->fetchColumn();
        }

        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = 'p.ID DESC';
        }

        $joins = '';
        $extraCols = 'NULL AS type_name, NULL AS client_name, NULL AS client_status_name, NULL AS product_name, NULL AS admin_name, NULL AS operator_name';
        if (Database::tableExists('base_procedure_types')) {
            $joins .= ' LEFT JOIN base_procedure_types t ON t.ID = p.TYPE';
            $extraCols = 't.TYPE AS type_name';
        } else {
            $extraCols = 'NULL AS type_name';
        }
        if (Database::tableExists('base_clients')) {
            $joins .= ' LEFT JOIN base_clients c ON c.id = p.ID_USER';
            $extraCols .= ', c.name AS client_name';
            if (Database::tableExists('base_client_statuses')) {
                $joins .= ' LEFT JOIN base_client_statuses cs ON cs.id = c.status_id';
                $extraCols .= ', cs.name AS client_status_name';
            } else {
                $extraCols .= ', NULL AS client_status_name';
            }
        } else {
            $extraCols .= ', NULL AS client_name, NULL AS client_status_name';
        }
        if (Database::tableExists('base_products')) {
            $joins .= ' LEFT JOIN base_products g ON g.id = p.ID_GOOD';
            $extraCols .= ', g.name AS product_name';
        } else {
            $extraCols .= ', NULL AS product_name';
        }
        if (Database::tableExists('base_users')) {
            $joins .= ' LEFT JOIN base_users ua ON ua.id = p.ID_ADMIN';
            $joins .= ' LEFT JOIN base_users uo ON uo.id = p.ID_OPERATOR';
            $extraCols .= ', COALESCE(NULLIF(ua.name, \'\'), ua.login) AS admin_name';
            $extraCols .= ', COALESCE(NULLIF(uo.name, \'\'), uo.login) AS operator_name';
        } else {
            $extraCols .= ', NULL AS admin_name, NULL AS operator_name';
        }

        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $branchCol = $hasBranch ? 'p.ID_BRANCH AS id_branch,' : '0 AS id_branch,';
        $sql = "SELECT p.ID AS id, p.DTCREATE AS dtcreate, p.DTSTART AS dtstart, p.DTEND AS dtend,
                       p.DTEND_PLAN AS dtend_plan, p.ID_OPERATOR AS id_operator, p.ID_ADMIN AS id_admin,
                       p.ID_GOOD AS id_good, p.ID_TABLE AS id_table, p.ID_USER AS id_user,
                       p.ID_TERMINAL AS id_terminal, p.TYPE AS type, p.SUMM AS summ,
                       p.SUMM_DEFAULT AS summ_default, p.NOTICE AS notice, p.ENABLED AS enabled,
                       p.TOKEN AS token, p.ID_EVENT_PARENT AS id_event_parent,
                       p.`1C_ID` AS onec_id, p.`1C_BRACELET` AS onec_bracelet, p.RESTORED AS restored,
                       $branchCol
                       $extraCols
                FROM base_procedures p
                $joins
                WHERE $sqlWhere
                ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /**
     * Enabled procedures per calendar day (PHP timezone). Staff matches the day board:
     * operator or admin.
     *
     * @return array<string,int>
     */
    public static function countsByDay(int $fromTs, int $toTs, int $staffId = 0): array
    {
        if ($fromTs <= 0 || $toTs <= $fromTs || !Database::tableExists('base_procedures')) {
            return [];
        }
        $sql = 'SELECT DTSTART AS dtstart FROM base_procedures WHERE DTSTART >= ? AND DTSTART < ? AND ENABLED = 1';
        $params = [$fromTs, $toTs];
        if ($staffId > 0) {
            $sql .= ' AND (ID_OPERATOR = ? OR ID_ADMIN = ?)';
            $params[] = $staffId;
            $params[] = $staffId;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $day = date('Y-m-d', (int)($row['dtstart'] ?? 0));
            $out[$day] = ($out[$day] ?? 0) + 1;
        }
        return $out;
    }

    /**
     * Calendar helper: enabled procedures whose DTSTART falls in [scanStart, scanEnd).
     * Cancelled (ENABLED=0, not restored) are omitted — same as dayColumnStats.
     *
     * @return list<array<string,mixed>>
     */
    public static function listForDayRange(int $scanStart, int $scanEnd, ?int $staffId = null, ?int $branchId = null): array
    {
        if (!Database::tableExists('base_procedures') || $scanEnd <= $scanStart) {
            return [];
        }
        $pdo = Database::pdo();
        $where = 'p.DTSTART >= ? AND p.DTSTART < ? AND p.ENABLED = 1';
        $params = [$scanStart, $scanEnd];
        if ($staffId !== null && $staffId > 0) {
            $where .= ' AND (p.ID_OPERATOR = ? OR p.ID_ADMIN = ?)';
            $params[] = $staffId;
            $params[] = $staffId;
        }
        $hasBranch = self::hasBranchCol();
        if ($branchId !== null && $branchId > 0 && $hasBranch) {
            $where .= ' AND p.ID_BRANCH = ?';
            $params[] = $branchId;
        }

        $joins = '';
        $extraCols = 'NULL AS type_name, NULL AS client_name, NULL AS client_tel, NULL AS product_name, NULL AS admin_name, NULL AS operator_name';
        if (Database::tableExists('base_procedure_types')) {
            $joins .= ' LEFT JOIN base_procedure_types t ON t.ID = p.TYPE';
            $extraCols = 't.TYPE AS type_name, NULL AS client_name, NULL AS client_tel, NULL AS product_name, NULL AS admin_name, NULL AS operator_name';
        }
        if (Database::tableExists('base_clients')) {
            $joins .= ' LEFT JOIN base_clients c ON c.id = p.ID_USER';
            $extraCols = preg_replace('/NULL AS client_name/', 'c.name AS client_name', $extraCols, 1) ?? $extraCols;
            $telCol = Database::columnExists('base_clients', 'tel') ? 'c.tel' : 'NULL';
            $extraCols = preg_replace('/NULL AS client_tel/', $telCol . ' AS client_tel', $extraCols, 1) ?? $extraCols;
        }
        if (Database::tableExists('base_products')) {
            $joins .= ' LEFT JOIN base_products g ON g.id = p.ID_GOOD';
            $extraCols = preg_replace('/NULL AS product_name/', 'g.name AS product_name', $extraCols, 1) ?? $extraCols;
        }
        if (Database::tableExists('base_users')) {
            $joins .= ' LEFT JOIN base_users ua ON ua.id = p.ID_ADMIN';
            $joins .= ' LEFT JOIN base_users uo ON uo.id = p.ID_OPERATOR';
            $extraCols = preg_replace('/NULL AS admin_name/', "COALESCE(NULLIF(ua.name, ''), ua.login) AS admin_name", $extraCols, 1) ?? $extraCols;
            $extraCols = preg_replace('/NULL AS operator_name/', "COALESCE(NULLIF(uo.name, ''), uo.login) AS operator_name", $extraCols, 1) ?? $extraCols;
        }

        $branchCol = $hasBranch ? 'p.ID_BRANCH AS id_branch,' : '0 AS id_branch,';
        $st = $pdo->prepare(
            "SELECT p.ID AS id, p.DTSTART AS dtstart, p.DTEND AS dtend,
                    p.ID_OPERATOR AS id_operator, p.ID_ADMIN AS id_admin,
                    p.ID_GOOD AS id_good, p.ID_USER AS id_user, p.TYPE AS type,
                    p.SUMM AS summ, p.SUMM_DEFAULT AS summ_default, p.RESTORED AS restored,
                    p.ENABLED AS enabled, p.ID_EVENT_PARENT AS id_event_parent,
                    p.NOTICE AS notice, $branchCol
                    $extraCols
             FROM base_procedures p
             $joins
             WHERE $where
             ORDER BY p.DTSTART ASC, p.ID ASC"
        );
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_procedures')) {
            return null;
        }
        $pdo = Database::pdo();
        $joins = '';
        $extraCols = 'NULL AS type_name';
        if (Database::tableExists('base_procedure_types')) {
            $joins .= ' LEFT JOIN base_procedure_types t ON t.ID = p.TYPE';
            $extraCols = 't.TYPE AS type_name';
        }
        if (Database::tableExists('base_clients')) {
            $joins .= ' LEFT JOIN base_clients c ON c.id = p.ID_USER';
            $extraCols .= ', c.name AS client_name';
        } else {
            $extraCols .= ', NULL AS client_name';
        }
        if (Database::tableExists('base_products')) {
            $joins .= ' LEFT JOIN base_products g ON g.id = p.ID_GOOD';
            $extraCols .= ', g.name AS product_name';
        } else {
            $extraCols .= ', NULL AS product_name';
        }
        if (Database::tableExists('base_users')) {
            $joins .= ' LEFT JOIN base_users ua ON ua.id = p.ID_ADMIN';
            $joins .= ' LEFT JOIN base_users uo ON uo.id = p.ID_OPERATOR';
            $extraCols .= ', COALESCE(NULLIF(ua.name, \'\'), ua.login) AS admin_name';
            $extraCols .= ', COALESCE(NULLIF(uo.name, \'\'), uo.login) AS operator_name';
        } else {
            $extraCols .= ', NULL AS admin_name, NULL AS operator_name';
        }
        $branchCol = self::hasBranchCol() ? 'p.ID_BRANCH AS id_branch,' : '0 AS id_branch,';
        $st = $pdo->prepare(
            "SELECT p.ID AS id, p.DTCREATE AS dtcreate, p.DTSTART AS dtstart, p.DTEND AS dtend,
                    p.DTEND_PLAN AS dtend_plan, p.ID_OPERATOR AS id_operator, p.ID_ADMIN AS id_admin,
                    p.ID_GOOD AS id_good, p.ID_TABLE AS id_table, p.ID_USER AS id_user,
                    p.ID_TERMINAL AS id_terminal, p.TYPE AS type, p.SUMM AS summ,
                    p.SUMM_DEFAULT AS summ_default, p.NOTICE AS notice, p.ENABLED AS enabled,
                    p.TOKEN AS token, p.ID_EVENT_PARENT AS id_event_parent,
                    p.`1C_ID` AS onec_id, p.`1C_BRACELET` AS onec_bracelet, p.RESTORED AS restored,
                    $branchCol
                    $extraCols
             FROM base_procedures p
             $joins
             WHERE p.ID = ?
             LIMIT 1"
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Tables module off → massage-table id is always 1. */
    public static function normalizeTableId(int $idTable): int
    {
        if (class_exists('TablesRepository', false)) {
            return TablesRepository::normalizeId($idTable);
        }
        return $idTable > 0 ? $idTable : 1;
    }

    /**
     * Create missing journal rows for each product in an event CONTENT.
     * Idempotent on (ID_EVENT_PARENT, ID_GOOD).
     *
     * @return array{created:list<int>,skipped:list<int>}
     */
    public static function createFromEvent(int $eventId, ?int $onlyGoodId = null): array
    {
        if ($eventId < 1 || !class_exists('EventsRepository', false)) {
            throw new InvalidArgumentException(t('procedures.err.event_required'));
        }
        $event = EventsRepository::find($eventId);
        if (!$event) {
            throw new InvalidArgumentException(t('procedures.err.event_not_found', ['id' => $eventId]));
        }
        if (!empty($event['is_block'])) {
            throw new InvalidArgumentException(t('procedures.err.event_is_block'));
        }
        if ((int)($event['id_user'] ?? 0) < 1) {
            throw new InvalidArgumentException(t('procedures.err.event_no_client'));
        }
        $items = is_array($event['items'] ?? null) ? $event['items'] : [];
        if ($items === [] && class_exists('EventItemsRepository', false)) {
            $items = EventItemsRepository::listByEvent($eventId);
        }
        if ($onlyGoodId !== null && $onlyGoodId > 0) {
            $items = array_values(array_filter(
                $items,
                static fn(array $it): bool => (int)($it['id_good'] ?? 0) === $onlyGoodId
            ));
        }
        if ($items === []) {
            throw new InvalidArgumentException(t('procedures.err.event_no_content'));
        }

        $dayStart = (int)$event['dtstart'];
        if ($dayStart > 0) {
            $dayStart = (int)strtotime(date('Y-m-d 00:00:00', $dayStart));
        }
        $idTable = 1;
        if ($dayStart > 0 && class_exists('WorkweeksRepository', false)) {
            $shift = WorkweeksRepository::findByDayOperator($dayStart, (int)$event['id_operator']);
            if ($shift) {
                $idTable = self::normalizeTableId((int)$shift['id_table']);
            }
        } else {
            $idTable = self::normalizeTableId(0);
        }

        $idAdmin = self::resolveDeskAdmin($dayStart, (int)$event['dtstart']);

        $created = [];
        $skipped = [];
        $cursor = (int)$event['dtstart'] > 0 ? (int)$event['dtstart'] : time();
        $eventEnd = (int)$event['dtend'];
        $serviceItems = [];
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $gid = (int)($it['id_good'] ?? 0);
            if ($gid < 1) {
                continue;
            }
            $product = ProductsRepository::find($gid);
            if ($product && !empty($product['is_material'])) {
                continue; // cosmetics / materials stay commercial lines only
            }
            $serviceItems[] = $it;
        }
        if ($serviceItems === []) {
            throw new InvalidArgumentException(t('procedures.err.event_no_content'));
        }

        foreach ($serviceItems as $it) {
            $gid = (int)$it['id_good'];
            if (self::existsForEventGood($eventId, $gid)) {
                $skipped[] = $gid;
                continue;
            }
            $product = ProductsRepository::find($gid);
            $typeId = $product ? (int)($product['type_id'] ?? 0) : 0;
            if ($typeId < 1) {
                throw new InvalidArgumentException(t('procedures.err.product_no_type', ['id' => $gid]));
            }
            $unit = (float)($it['price'] ?? ($product['price'] ?? 0));
            $qty = max(1, (int)($it['qty'] ?? 1));
            $summ = (int)round($unit * $qty);
            $dur = $product ? max(0, (int)($product['time_sec'] ?? 0)) : 0;
            if ($dur < 1) {
                $dur = 3600;
            }
            $dtend = $cursor + $dur;
            if ($eventEnd > $cursor && $dtend > $eventEnd && count($serviceItems) === 1) {
                $dtend = $eventEnd;
            }
            $newId = self::create([
                'dtstart' => $cursor,
                'dtend' => $dtend,
                'dtend_plan' => $dtend,
                'id_operator' => (int)$event['id_operator'],
                'id_admin' => $idAdmin,
                'id_good' => $gid,
                'id_table' => $idTable,
                'id_user' => (int)$event['id_user'],
                'id_terminal' => 0,
                'type' => $typeId,
                'summ' => max(0, $summ),
                'summ_default' => max(0, $summ),
                'notice' => '',
                'enabled' => 1,
                'token' => '',
                'id_event_parent' => $eventId,
                'onec_id' => '',
                'onec_bracelet' => '',
                'restored' => 0,
                'id_branch' => (int)($event['id_branch'] ?? 0),
            ]);
            $created[] = $newId;
            $cursor = $dtend;
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * Desk admin (ID_ADMIN) for a procedure started from a calendar event:
     * prefer the acting SHOW_ADMINISTRATOR_DATA user, else a desk/assist staff
     * on shift that day (ASSIST_TEAM or SHOW_ADMINISTRATOR_DATA without CAN_BE_ASSIGNED).
     */
    public static function resolveDeskAdmin(int $dayStart, int $atTs = 0): int
    {
        $authId = max(0, Auth::userId());
        if ($authId > 0 && (
            Auth::capability('SHOW_ADMINISTRATOR_DATA')
            || Auth::capability('SUPERADMIN_ACCESS')
        )) {
            return $authId;
        }

        if ($dayStart > 0 && class_exists('WorkweeksRepository', false)) {
            $shifts = WorkweeksRepository::listForDay($dayStart);
            /** @var array<int,bool> $statusIsDesk */
            $statusIsDesk = [];
            $candidates = [];
            foreach ($shifts as $sh) {
                if (!is_array($sh)) {
                    continue;
                }
                $op = (int)($sh['id_operator'] ?? 0);
                if ($op < 1) {
                    continue;
                }
                $assist = (int)($sh['assist_team'] ?? 0) > 0;
                $isDesk = $assist;
                if (!$isDesk) {
                    $statusId = (int)($sh['ID_STATUS'] ?? 0);
                    if ($statusId > 0 && !array_key_exists($statusId, $statusIsDesk)) {
                        $st = class_exists('StatusesRepository', false)
                            ? StatusesRepository::find($statusId)
                            : null;
                        $statusIsDesk[$statusId] = is_array($st)
                            && !empty($st['SHOW_ADMINISTRATOR_DATA'])
                            && empty($st['CAN_BE_ASSIGNED']);
                    }
                    $isDesk = $statusId > 0 && !empty($statusIsDesk[$statusId]);
                }
                if (!$isDesk) {
                    continue;
                }
                $score = $assist ? 2 : 1;
                if ($authId > 0 && $op === $authId) {
                    $score += 10;
                }
                // $atTs reserved for shift-overlap preference when WW rows expose start/end.
                if ($atTs > 0 && isset($sh['dt_start'], $sh['dt_end'])) {
                    $from = (int)$sh['dt_start'];
                    $to = (int)$sh['dt_end'];
                    if ($from > 0 && $to > $from && $atTs >= $from && $atTs < $to) {
                        $score += 3;
                    }
                }
                $candidates[] = ['id' => $op, 'score' => $score];
            }
            if ($candidates !== []) {
                usort(
                    $candidates,
                    static function (array $a, array $b): int {
                        $byScore = $b['score'] <=> $a['score'];
                        return $byScore !== 0 ? $byScore : ($a['id'] <=> $b['id']);
                    }
                );
                return (int)$candidates[0]['id'];
            }
        }

        return $authId;
    }

    public static function existsForEventGood(int $eventId, int $goodId): bool
    {
        if ($eventId < 1 || $goodId < 1 || !Database::tableExists('base_procedures')) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_procedures WHERE ID_EVENT_PARENT = ? AND ID_GOOD = ? LIMIT 1'
        );
        $st->execute([$eventId, $goodId]);
        return (bool)$st->fetchColumn();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listByEventParent(int $eventId): array
    {
        if ($eventId < 1 || !Database::tableExists('base_procedures')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_GOOD AS id_good, DTSTART AS dtstart, DTEND AS dtend,
                    SUMM AS summ, ENABLED AS enabled, ID_EVENT_PARENT AS id_event_parent
             FROM base_procedures
             WHERE ID_EVENT_PARENT = ?
             ORDER BY DTSTART ASC, ID ASC'
        );
        $st->execute([$eventId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<int> */
    public static function idsByEventParent(int $eventId): array
    {
        $ids = [];
        foreach (self::listByEventParent($eventId) as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Keep journal rows glued to a moved visit: shift times by $deltaSec, sync operator/client.
     *
     * @return int number of rows updated
     */
    public static function syncAfterEventMove(
        int $eventId,
        int $deltaSec,
        ?int $idOperator = null,
        ?int $idUser = null
    ): int {
        if ($eventId < 1 || !Database::tableExists('base_procedures')) {
            return 0;
        }
        if ($deltaSec === 0 && $idOperator === null && $idUser === null) {
            return 0;
        }
        $rows = self::listByEventParent($eventId);
        if ($rows === []) {
            return 0;
        }
        $sets = [];
        $params = [];
        if ($deltaSec !== 0) {
            $sets[] = 'DTSTART = DTSTART + ?';
            $params[] = $deltaSec;
            $sets[] = 'DTEND = DTEND + ?';
            $params[] = $deltaSec;
            if (Database::columnExists('base_procedures', 'DTEND_PLAN')) {
                $sets[] = 'DTEND_PLAN = CASE WHEN DTEND_PLAN > 0 THEN DTEND_PLAN + ? ELSE DTEND_PLAN END';
                $params[] = $deltaSec;
            }
        }
        if ($idOperator !== null && $idOperator > 0) {
            $sets[] = 'ID_OPERATOR = ?';
            $params[] = $idOperator;
        }
        if ($idUser !== null && $idUser > 0) {
            $sets[] = 'ID_USER = ?';
            $params[] = $idUser;
        }
        if ($sets === []) {
            return 0;
        }
        $params[] = $eventId;
        $st = Database::pdo()->prepare(
            'UPDATE base_procedures SET ' . implode(', ', $sets) . ' WHERE ID_EVENT_PARENT = ?'
        );
        $st->execute($params);
        $done = $st->rowCount();
        if ($done > 0 && class_exists('ResourceBooking', false) && ResourceBooking::ready()) {
            foreach (self::listByEventParent($eventId) as $row) {
                ResourceBooking::syncProcedure($row);
            }
        }
        return $done;
    }

    /**
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function dataFromPost(array $post): array
    {
        $type = max(0, (int)($post['type'] ?? 0));
        if ($type < 1) {
            throw new InvalidArgumentException(t('procedures.err.type_required'));
        }
        $idUser = max(0, (int)($post['id_user'] ?? 0));
        if ($idUser < 1) {
            throw new InvalidArgumentException(t('procedures.err.client_required'));
        }
        $idGood = max(0, (int)($post['id_good'] ?? 0));
        if ($idGood < 1) {
            throw new InvalidArgumentException(t('procedures.err.product_required'));
        }

        $dtstart = self::localToTs((string)($post['dtstart'] ?? ''));
        if ($dtstart < 1) {
            $dtstart = time();
        }
        $dtend = self::localToTs((string)($post['dtend'] ?? ''));
        $dtendPlan = self::localToTs((string)($post['dtend_plan'] ?? ''));

        $token = mb_substr(trim((string)($post['token'] ?? '')), 0, 32);

        $idOperator = max(0, (int)($post['id_operator'] ?? 0));
        $idEventParent = max(0, (int)($post['id_event_parent'] ?? 0));
        $idBranch = 0;
        if (self::hasBranchCol()) {
            if (array_key_exists('id_branch', $post) && (int)$post['id_branch'] > 0) {
                $idBranch = (int)$post['id_branch'];
                if (class_exists('BranchContext', false) && BranchContext::isActive()) {
                    BranchContext::assertBranchAccess($idBranch);
                }
            } elseif ($idEventParent > 0 && class_exists('EventsRepository', false)) {
                $ev = EventsRepository::find($idEventParent);
                $idBranch = (int)($ev['id_branch'] ?? 0);
            } elseif (class_exists('BranchContext', false) && BranchContext::isActive()) {
                $cur = BranchContext::currentBranchId();
                if ($cur > 0) {
                    $idBranch = $cur;
                } elseif ($idOperator > 0 && class_exists('WorkweeksRepository', false)) {
                    $dayStart = (int)strtotime(date('Y-m-d 00:00:00', $dtstart));
                    $shift = WorkweeksRepository::findByDayOperator($dayStart, $idOperator);
                    $idBranch = (int)($shift['id_branch'] ?? 0);
                }
                if ($idBranch < 1) {
                    $idBranch = BranchContext::defaultForWrite(false);
                }
            }
            if (class_exists('BranchContext', false) && BranchContext::isActive()) {
                $idBranch = BranchContext::requireWriteBranch($idBranch);
            }
        }

        return [
            'dtstart' => $dtstart,
            'dtend' => $dtend,
            'dtend_plan' => $dtendPlan,
            'id_operator' => $idOperator,
            'id_admin' => max(0, (int)($post['id_admin'] ?? 0)),
            'id_good' => $idGood,
            'id_table' => self::normalizeTableId((int)($post['id_table'] ?? 0)),
            'id_user' => $idUser,
            'id_terminal' => max(0, (int)($post['id_terminal'] ?? 0)),
            'type' => $type,
            'summ' => max(0, (int)($post['summ'] ?? 0)),
            'summ_default' => max(0, (int)($post['summ_default'] ?? 0)),
            'notice' => mb_substr(trim((string)($post['notice'] ?? '')), 0, 2000),
            'enabled' => !empty($post['enabled']) ? 1 : 0,
            'token' => $token,
            'id_event_parent' => $idEventParent,
            'onec_id' => mb_substr(trim((string)($post['onec_id'] ?? '')), 0, 40),
            'onec_bracelet' => mb_substr(trim((string)($post['onec_bracelet'] ?? '')), 0, 32),
            'restored' => !empty($post['restored']) ? 1 : 0,
            'id_branch' => $idBranch,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $token = (string)$data['token'];
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
        }
        $idBranch = max(0, (int)($data['id_branch'] ?? 0));
        if (self::hasBranchCol()) {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_procedures
                 (DTCREATE, DTSTART, DTEND, DTEND_PLAN, ID_OPERATOR, ID_ADMIN, ID_GOOD, ID_TABLE,
                  ID_USER, ID_TERMINAL, TYPE, SUMM, SUMM_DEFAULT, NOTICE, ENABLED, TOKEN,
                  ID_EVENT_PARENT, `1C_ID`, `1C_BRACELET`, RESTORED, ID_BRANCH)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                time(),
                $data['dtstart'],
                $data['dtend'],
                $data['dtend_plan'],
                $data['id_operator'],
                $data['id_admin'],
                $data['id_good'],
                $data['id_table'],
                $data['id_user'],
                $data['id_terminal'],
                $data['type'],
                $data['summ'],
                $data['summ_default'],
                $data['notice'],
                $data['enabled'],
                $token,
                $data['id_event_parent'],
                $data['onec_id'],
                $data['onec_bracelet'],
                $data['restored'],
                $idBranch,
            ]);
        } else {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_procedures
                 (DTCREATE, DTSTART, DTEND, DTEND_PLAN, ID_OPERATOR, ID_ADMIN, ID_GOOD, ID_TABLE,
                  ID_USER, ID_TERMINAL, TYPE, SUMM, SUMM_DEFAULT, NOTICE, ENABLED, TOKEN,
                  ID_EVENT_PARENT, `1C_ID`, `1C_BRACELET`, RESTORED)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                time(),
                $data['dtstart'],
                $data['dtend'],
                $data['dtend_plan'],
                $data['id_operator'],
                $data['id_admin'],
                $data['id_good'],
                $data['id_table'],
                $data['id_user'],
                $data['id_terminal'],
                $data['type'],
                $data['summ'],
                $data['summ_default'],
                $data['notice'],
                $data['enabled'],
                $token,
                $data['id_event_parent'],
                $data['onec_id'],
                $data['onec_bracelet'],
                $data['restored'],
            ]);
        }
        $newId = (int)Database::pdo()->lastInsertId();
        $notifyOwns = class_exists('ProceduresNotifyProvider', false)
            && ProceduresNotifyProvider::dispatch('procedures.created', $newId, $data);
        if (!$notifyOwns && class_exists('ProcedureBotNotify', false)) {
            ProcedureBotNotify::onSaved($newId, $data, 'new');
        }
        if (class_exists('ResourceBooking', false) && ResourceBooking::ready()) {
            ResourceBooking::syncProcedure(array_merge($data, ['id' => $newId, 'id_branch' => $idBranch]));
        }
        return $newId;
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid procedure id');
        }
        if (self::hasBranchCol() && array_key_exists('id_branch', $data)) {
            $st = Database::pdo()->prepare(
                'UPDATE base_procedures SET
                 DTSTART = ?, DTEND = ?, DTEND_PLAN = ?, ID_OPERATOR = ?, ID_ADMIN = ?,
                 ID_GOOD = ?, ID_TABLE = ?, ID_USER = ?, ID_TERMINAL = ?, TYPE = ?,
                 SUMM = ?, SUMM_DEFAULT = ?, NOTICE = ?, ENABLED = ?, TOKEN = ?,
                 ID_EVENT_PARENT = ?, `1C_ID` = ?, `1C_BRACELET` = ?, RESTORED = ?, ID_BRANCH = ?
                 WHERE ID = ?'
            );
            $st->execute([
                $data['dtstart'],
                $data['dtend'],
                $data['dtend_plan'],
                $data['id_operator'],
                $data['id_admin'],
                $data['id_good'],
                $data['id_table'],
                $data['id_user'],
                $data['id_terminal'],
                $data['type'],
                $data['summ'],
                $data['summ_default'],
                $data['notice'],
                $data['enabled'],
                $data['token'],
                $data['id_event_parent'],
                $data['onec_id'],
                $data['onec_bracelet'],
                $data['restored'],
                max(0, (int)$data['id_branch']),
                $id,
            ]);
        } else {
            $st = Database::pdo()->prepare(
                'UPDATE base_procedures SET
                 DTSTART = ?, DTEND = ?, DTEND_PLAN = ?, ID_OPERATOR = ?, ID_ADMIN = ?,
                 ID_GOOD = ?, ID_TABLE = ?, ID_USER = ?, ID_TERMINAL = ?, TYPE = ?,
                 SUMM = ?, SUMM_DEFAULT = ?, NOTICE = ?, ENABLED = ?, TOKEN = ?,
                 ID_EVENT_PARENT = ?, `1C_ID` = ?, `1C_BRACELET` = ?, RESTORED = ?
                 WHERE ID = ?'
            );
            $st->execute([
                $data['dtstart'],
                $data['dtend'],
                $data['dtend_plan'],
                $data['id_operator'],
                $data['id_admin'],
                $data['id_good'],
                $data['id_table'],
                $data['id_user'],
                $data['id_terminal'],
                $data['type'],
                $data['summ'],
                $data['summ_default'],
                $data['notice'],
                $data['enabled'],
                $data['token'],
                $data['id_event_parent'],
                $data['onec_id'],
                $data['onec_bracelet'],
                $data['restored'],
                $id,
            ]);
        }
        $notifyOwns = class_exists('ProceduresNotifyProvider', false)
            && ProceduresNotifyProvider::dispatch('procedures.updated', $id, $data);
        if (!$notifyOwns && class_exists('ProcedureBotNotify', false)) {
            ProcedureBotNotify::onSaved($id, $data, 'update');
        }
        if (class_exists('ResourceBooking', false) && ResourceBooking::ready()) {
            ResourceBooking::syncProcedure(array_merge($data, ['id' => $id]));
        }
    }

    /**
     * @param list<int> $ids
     * @return int deleted count
     */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_procedures')) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $snap = [];
        if (class_exists('ProceduresNotifyProvider', false)) {
            $sel = Database::pdo()->prepare(
                "SELECT ID, DTSTART, ID_OPERATOR, ID_GOOD, ID_USER, TYPE FROM base_procedures WHERE ID IN ($placeholders)"
            );
            $sel->execute($ids);
            $snap = $sel->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $st = Database::pdo()->prepare("DELETE FROM base_procedures WHERE ID IN ($placeholders)");
        $st->execute($ids);
        $done = $st->rowCount();
        foreach ($snap as $row) {
            $data = [
                'dtstart' => (int)$row['DTSTART'],
                'id_operator' => (int)$row['ID_OPERATOR'],
                'id_good' => (int)$row['ID_GOOD'],
                'id_user' => (int)$row['ID_USER'],
                'type' => (int)$row['TYPE'],
            ];
            // Legacy ProcedureBotNotify never announced deletes; only the notify module does.
            ProceduresNotifyProvider::dispatch('procedures.cancelled', (int)$row['ID'], $data);
        }
        if ($done > 0 && class_exists('ResourceBooking', false) && ResourceBooking::ready()) {
            ResourceAllocationsRepository::releaseMany(
                ResourceAllocationsRepository::SOURCE_PROCEDURE,
                $ids
            );
        }
        return $done;
    }

    /**
     * Procedure ids with ID_ADMIN=$adminId whose DTSTART falls on $date (Y-m-d, app TZ).
     *
     * @return list<int>
     */
    public static function idsByAdminOnDate(int $adminId, string $date, int $limit = 500): array
    {
        $adminId = max(0, $adminId);
        $date = trim($date);
        $limit = max(1, min(2000, $limit));
        if ($adminId < 1 || $date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            || !Database::tableExists('base_procedures')
        ) {
            return [];
        }
        $from = strtotime($date . ' 00:00:00');
        $to = strtotime($date . ' 23:59:59');
        if ($from === false || $to === false) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_procedures
             WHERE ID_ADMIN = ? AND DTSTART >= ? AND DTSTART <= ?
             ORDER BY ID ASC
             LIMIT ' . $limit
        );
        $st->execute([$adminId, (int)$from, (int)$to]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return int updated count
     */
    public static function setAdminByIds(array $ids, int $adminId): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_procedures')) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([max(0, $adminId)], $ids);
        $st = Database::pdo()->prepare(
            "UPDATE base_procedures SET ID_ADMIN = ? WHERE ID IN ($placeholders)"
        );
        $st->execute($params);
        return $st->rowCount();
    }

    public static function countByTypeId(int $typeId): int
    {
        if ($typeId < 1 || !Database::tableExists('base_procedures')) {
            return 0;
        }
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_procedures WHERE TYPE = ?');
        $st->execute([$typeId]);
        return (int)$st->fetchColumn();
    }

    public static function countByClientId(int $clientId): int
    {
        if ($clientId < 1 || !Database::tableExists('base_procedures')) {
            return 0;
        }
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_procedures WHERE ID_USER = ?');
        $st->execute([$clientId]);
        return (int)$st->fetchColumn();
    }

    /**
     * Calendar day footer aggregates (oper $STATS lite).
     * Cash revenue excludes RESTORED>0 and internal 1C_ID=999.
     * Restored rows still count on the masseur/admin staff lines (and commission base)
     * so the footer matches payroll; they also feed the separate «ВОССТАНОВЛЕНО» total.
     *
     * @return array{
     *   operators: array<int,array<string,mixed>>,
     *   revenue: float,
     *   restored: float,
     *   proc_count: int,
     *   promo_count: int
     * }
     */
    public static function dayColumnStats(int $dayStart, int $dayEnd, ?int $staffId = null): array
    {
        $empty = [
            'operators' => [],
            'revenue' => 0.0,
            'restored' => 0.0,
            'proc_count' => 0,
            'promo_count' => 0,
        ];
        if (!Database::tableExists('base_procedures') || $dayEnd <= $dayStart) {
            return $empty;
        }
        $staffKey = ($staffId !== null && $staffId > 0) ? (int)$staffId : 0;
        $cacheKey = $dayStart . '|' . $dayEnd . '|' . $staffKey;
        if (isset(self::$dayColumnStatsCache[$cacheKey])) {
            return self::$dayColumnStatsCache[$cacheKey];
        }

        $where = 'p.DTSTART >= ? AND p.DTSTART < ? AND p.ENABLED = 1';
        $params = [$dayStart, $dayEnd];
        if ($staffKey > 0) {
            $where .= ' AND (p.ID_OPERATOR = ? OR p.ID_ADMIN = ?)';
            $params[] = $staffKey;
            $params[] = $staffKey;
        }

        $joins = '';
        $nameCols = 'NULL AS operator_name, NULL AS is_hidden, 0 AS ID_STATUS,
                     NULL AS admin_name, 0 AS admin_is_hidden, 0 AS admin_id_status';
        if (Database::tableExists('base_users')) {
            $joins = ' LEFT JOIN base_users u ON u.id = p.ID_OPERATOR
                       LEFT JOIN base_users ua ON ua.id = p.ID_ADMIN';
            $nameCols = "COALESCE(NULLIF(u.name, ''), u.login) AS operator_name,
                         COALESCE(u.IS_HIDDEN, 0) AS is_hidden,
                         COALESCE(u.ID_STATUS, 0) AS ID_STATUS,
                         COALESCE(NULLIF(ua.name, ''), ua.login) AS admin_name,
                         COALESCE(ua.IS_HIDDEN, 0) AS admin_is_hidden,
                         COALESCE(ua.ID_STATUS, 0) AS admin_id_status";
        }

        $st = Database::pdo()->prepare(
            "SELECT p.ID_OPERATOR AS id_operator, p.ID_ADMIN AS id_admin,
                    p.SUMM AS summ, p.SUMM_DEFAULT AS summ_default,
                    p.RESTORED AS restored, p.`1C_ID` AS onec_id, p.TYPE AS type,
                    $nameCols
             FROM base_procedures p
             $joins
             WHERE $where
             ORDER BY p.DTSTART ASC"
        );
        $st->execute($params);

        $ops = [];
        $revenue = 0.0;
        $restored = 0.0;
        $procCount = 0;
        $promoCount = 0;

        $ensureOp = static function (array &$ops, int $uid, string $name, bool $isHidden, int $idStatus): void {
            if ($uid < 1 || isset($ops[$uid])) {
                return;
            }
            $name = trim($name);
            if ($name === '') {
                $name = '#' . $uid;
            }
            $ops[$uid] = [
                'id' => $uid,
                'label' => $name,
                'acronym' => class_exists('CalendarTimeline', false)
                    ? CalendarTimeline::acronym($name)
                    : mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8'),
                'is_hidden' => $isHidden,
                'ID_STATUS' => $idStatus,
                'summ' => 0.0,
                'proc_count' => 0,
                'promo_count' => 0,
                'sums_by_type' => [],
                // Procedures where this user is ID_ADMIN (desk/terminal) — display + seed.
                'admin_proc_count' => 0,
                'admin_summ' => 0.0,
            ];
        };

        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $oid = (int)($row['id_operator'] ?? 0);
            $aid = (int)($row['id_admin'] ?? 0);
            $sum = (float)($row['summ'] ?? 0);
            $rest = (int)($row['restored'] ?? 0);
            $onec = trim((string)($row['onec_id'] ?? ''));
            $tid = (int)($row['type'] ?? 0);

            $isRestored = $rest > 0;
            if ($isRestored) {
                $restored += $sum;
            } elseif ($onec === '999') {
                // Internal/employee-settle stubs: skip cash + staff lines.
                // Restored rows keep staff attribution even when 1C_ID stays 999.
                continue;
            }

            // Performer column (ID_OPERATOR): staff line + commission base.
            // Cash day revenue skips restored (shown separately as ВОССТАНОВЛЕНО).
            if ($oid > 0) {
                $ensureOp(
                    $ops,
                    $oid,
                    (string)($row['operator_name'] ?? ''),
                    (int)($row['is_hidden'] ?? 0) > 0,
                    (int)($row['ID_STATUS'] ?? 0)
                );
                $ops[$oid]['summ'] += $sum;
                $ops[$oid]['proc_count']++;
                $ops[$oid]['sums_by_type'][$tid] = ($ops[$oid]['sums_by_type'][$tid] ?? 0.0) + $sum;
                if (!$isRestored) {
                    $revenue += $sum;
                    $procCount++;
                    $def = (float)($row['summ_default'] ?? 0);
                    if ($def > 0 && abs($sum - $def) > 0.01) {
                        $ops[$oid]['promo_count']++;
                        $promoCount++;
                    }
                }
            }

            // Desk/terminal column (ID_ADMIN): count only — pay uses separate ID_ADMIN sums.
            if ($aid > 0) {
                $ensureOp(
                    $ops,
                    $aid,
                    (string)($row['admin_name'] ?? ''),
                    (int)($row['admin_is_hidden'] ?? 0) > 0,
                    (int)($row['admin_id_status'] ?? 0)
                );
                if (!isset($ops[$aid]['admin_proc_count'])) {
                    $ops[$aid]['admin_proc_count'] = 0;
                    $ops[$aid]['admin_summ'] = 0.0;
                }
                $ops[$aid]['admin_proc_count']++;
                $ops[$aid]['admin_summ'] += $sum;
            }
        }

        $result = [
            'operators' => $ops,
            'revenue' => $revenue,
            'restored' => $restored,
            'proc_count' => $procCount,
            'promo_count' => $promoCount,
        ];
        self::$dayColumnStatsCache[$cacheKey] = $result;
        return $result;
    }

    /**
     * Month-to-date revenue vs same window last year (oper calculateAdminBonus mode=1 / ГкГ).
     * Windows: month start → end of $dayTs (or now if that calendar day is today).
     * Cash formula: ENABLED=1 AND RESTORED<1 (no 1C_ID=999 filter — oper parity).
     *
     * @return array{current:float,last_year:float,pct:float,is_today:bool}
     */
    public static function monthYoYRevenue(int $dayTs): array
    {
        $empty = [
            'current' => 0.0,
            'last_year' => 0.0,
            'pct' => 0.0,
            'is_today' => false,
        ];
        if ($dayTs < 1 || !Database::tableExists('base_procedures')) {
            return $empty;
        }
        $dayStart = (int)strtotime(date('Y-m-d 00:00:00', $dayTs));
        if (isset(self::$monthYoYCache[$dayStart])) {
            return self::$monthYoYCache[$dayStart];
        }

        $now = class_exists('DemoMode', false) ? DemoMode::now() : time();
        $todayStart = (int)strtotime(date('Y-m-d 00:00:00', $now));
        $isToday = $dayStart === $todayStart;
        $isFuture = $dayStart > $todayStart;
        if ($isFuture) {
            self::$monthYoYCache[$dayStart] = $empty;

            return $empty;
        }

        $y = (int)date('Y', $dayStart);
        $m = (int)date('n', $dayStart);
        $d = (int)date('j', $dayStart);
        $monthStart = (int)mktime(0, 0, 0, $m, 1, $y);
        if ($isToday) {
            $currentEnd = $now;
            $lastYearEnd = (int)mktime(
                (int)date('H', $now),
                (int)date('i', $now),
                (int)date('s', $now),
                $m,
                $d,
                $y - 1
            );
        } else {
            $currentEnd = (int)mktime(23, 59, 59, $m, $d, $y);
            $lastYearEnd = (int)mktime(23, 59, 59, $m, $d, $y - 1);
        }
        $lastYearMonthStart = (int)mktime(0, 0, 0, $m, 1, $y - 1);

        $sumRange = static function (int $from, int $to): float {
            if ($to < $from) {
                return 0.0;
            }
            $st = Database::pdo()->prepare(
                'SELECT COALESCE(SUM(SUMM), 0) FROM base_procedures
                 WHERE DTSTART >= ? AND DTSTART <= ?
                   AND ENABLED = 1 AND RESTORED < 1'
            );
            $st->execute([$from, $to]);

            return (float)$st->fetchColumn();
        };

        $current = $sumRange($monthStart, $currentEnd);
        $lastYear = $sumRange($lastYearMonthStart, $lastYearEnd);
        // Never divide by zero; callers hide the chip when last_year <= 0.
        $pct = $lastYear > 0
            ? round(($current / $lastYear) * 100, 1)
            : 0.0;

        $result = [
            'current' => $current,
            'last_year' => $lastYear,
            'pct' => $pct,
            'is_today' => $isToday,
        ];
        self::$monthYoYCache[$dayStart] = $result;

        return $result;
    }

    /**
     * Re-enable a cancelled procedure after restore settlement (oper DoAfterSaveBeforeExit).
     */
    public static function applyRestore(int $id): void
    {
        if ($id < 1 || !Database::tableExists('base_procedures')) {
            throw new InvalidArgumentException(t('procedures.err.not_found', ['id' => $id]));
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_procedures SET RESTORED = 1, SUMM = SUMM_DEFAULT, ENABLED = 1 WHERE ID = ?'
        );
        $st->execute([$id]);
        if ($st->rowCount() < 1) {
            // Row may already match target state; ensure it exists.
            $check = Database::pdo()->prepare('SELECT ID FROM base_procedures WHERE ID = ? LIMIT 1');
            $check->execute([$id]);
            if (!$check->fetchColumn()) {
                throw new InvalidArgumentException(t('procedures.err.not_found', ['id' => $id]));
            }
        }
    }
}
