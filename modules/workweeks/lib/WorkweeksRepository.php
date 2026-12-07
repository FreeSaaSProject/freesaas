<?php
declare(strict_types=1);

final class WorkweeksRepository
{
    /** @var array<string,array<int,list<array<string,mixed>>>> request memo for listForDayRange */
    private static $rangeShiftsCache = [];

    /** @var array<int,list<array<string,mixed>>> per-day slices filled from range queries */
    private static $dayShiftsCache = [];

    /** @var array<int,float> PRICE_COL → pay units (request memo) */
    private static $payUnitsCache = [];

    /** When tables module is off / empty, massage-table id defaults to 1. */
    public static function tablesActive(): bool
    {
        return class_exists('TablesRepository', false) && TablesRepository::isActive();
    }

    /** @deprecated use tablesActive() */
    public static function cabinetsActive(): bool
    {
        return self::tablesActive();
    }

    public static function normalizeTableId(int $idTable): int
    {
        if (class_exists('TablesRepository', false)) {
            return TablesRepository::normalizeId($idTable);
        }
        return $idTable > 0 ? $idTable : 1;
    }

    private static function hasBranchCol(): bool
    {
        return class_exists('BranchesSchema', false) && BranchesSchema::hasBranchColumn('base_workweeks');
    }

    private static function resolveWriteBranchId(?int $requested, int $operatorId = 0): int
    {
        if (!self::hasBranchCol() || !class_exists('BranchContext', false) || !BranchContext::isActive()) {
            return max(0, (int)($requested ?? 0));
        }
        $resolved = 0;
        if ($requested !== null && $requested > 0) {
            BranchContext::assertBranchAccess($requested);
            $resolved = $requested;
        } else {
            $cur = BranchContext::currentBranchId();
            if ($cur > 0) {
                $resolved = $cur;
            } elseif ($operatorId > 0 && class_exists('StaffBranchesRepository', false)) {
                $opBranches = StaffBranchesRepository::branchIdsForUser($operatorId);
                if (count($opBranches) === 1) {
                    $resolved = (int)$opBranches[0];
                }
            }
            if ($resolved < 1) {
                $resolved = BranchContext::defaultForWrite(false);
            }
        }
        $resolved = BranchContext::requireWriteBranch($resolved);
        if ($resolved > 0 && $operatorId > 0) {
            BranchContext::assertOperatorInBranch($operatorId, $resolved);
        }
        return $resolved;
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        $op = Database::tableExists('base_users')
            ? "COALESCE(NULLIF(u.name, ''), u.login)"
            : 'w.ID_OPERATOR';
        return [
            'id' => 'w.ID',
            'dt' => 'w.DT',
            'operator' => $op,
            'price' => 'w.PRICE_COL',
            'mas_max' => 'w.MAS_MAX',
            'table' => 'w.ID_TABLE',
            'created' => 'w.DT_CREATE',
        ];
    }

    /**
     * CRUD list of shift rows.
     *
     * @param array{
     *   q?:string,user_id?:int,date_from?:string,date_to?:string,
     *   order?:string,limit?:int,offset?:int
     * } $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_workweeks')) {
            return ['items' => [], 'total' => 0];
        }
        $pdo = Database::pdo();
        $where = ['1=1'];
        $params = [];
        $q = trim((string)($opts['q'] ?? ''));
        $userId = (int)($opts['user_id'] ?? 0);
        $dateFrom = trim((string)($opts['date_from'] ?? ''));
        $dateTo = trim((string)($opts['date_to'] ?? ''));

        $joins = '';
        $extra = 'NULL AS operator_name';
        if (Database::tableExists('base_users')) {
            $joins = ' LEFT JOIN base_users u ON u.id = w.ID_OPERATOR';
            $extra = "COALESCE(NULLIF(u.name, ''), u.login) AS operator_name";
        }
        $hasBranch = self::hasBranchCol();
        $branchCol = $hasBranch ? 'w.ID_BRANCH AS id_branch' : '0 AS id_branch';
        if ($hasBranch && class_exists('BranchContext', false) && BranchContext::isActive()) {
            $reqBranch = array_key_exists('branch_id', $opts) && $opts['branch_id'] !== null
                ? (int)$opts['branch_id']
                : null;
            $bf = BranchContext::sqlFilter('w.ID_BRANCH', $reqBranch, false);
            if ($bf['sql'] !== '') {
                $where[] = $bf['sql'];
                foreach ($bf['params'] as $bp) {
                    $params[] = $bp;
                }
            }
        }

        if ($userId > 0) {
            $where[] = 'w.ID_OPERATOR = ?';
            $params[] = $userId;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $ts = strtotime($dateFrom . ' 00:00:00');
            if ($ts !== false) {
                $where[] = 'w.DT >= ?';
                $params[] = (int)$ts;
            }
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $ts = strtotime($dateTo . ' 00:00:00');
            if ($ts !== false) {
                $where[] = 'w.DT <= ?';
                $params[] = (int)$ts;
            }
        }
        if ($q !== '') {
            if (ctype_digit($q)) {
                $where[] = '(w.ID = ? OR w.ID_OPERATOR = ? OR w.ID_TABLE = ?)';
                $params[] = (int)$q;
                $params[] = (int)$q;
                $params[] = (int)$q;
            } elseif (Database::tableExists('base_users')) {
                $where[] = "(COALESCE(NULLIF(u.name, ''), u.login) LIKE ?)";
                $params[] = '%' . $q . '%';
            }
        }

        $sqlWhere = implode(' AND ', $where);
        $stc = $pdo->prepare(
            "SELECT COUNT(*) FROM base_workweeks w $joins WHERE $sqlWhere"
        );
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? '')) ?: 'w.DT DESC, w.ID DESC';
        // operator_name is an alias — MySQL allows ORDER BY alias in SELECT.
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = "SELECT w.ID AS id, w.ID_OPERATOR AS id_operator, w.ID_OPERATOR_CREATE AS id_operator_create,
                       w.DT_CREATE AS dt_create, w.DT AS dt, w.PRICE_COL AS price_col,
                       w.ID_TABLE AS id_table, w.MAS_MAX AS mas_max, $branchCol, $extra
                FROM base_workweeks w
                $joins
                WHERE $sqlWhere
                ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = [
                'id' => (int)$row['id'],
                'id_operator' => (int)$row['id_operator'],
                'id_operator_create' => (int)$row['id_operator_create'],
                'dt_create' => (int)$row['dt_create'],
                'dt' => (int)$row['dt'],
                'date' => date('Y-m-d', (int)$row['dt']),
                'date_label' => date('d.m.Y', (int)$row['dt']),
                'price_col' => (int)$row['price_col'],
                'id_table' => (int)$row['id_table'],
                'mas_max' => (int)$row['mas_max'],
                'id_branch' => (int)($row['id_branch'] ?? 0),
                'operator_name' => (string)($row['operator_name'] ?? ''),
            ];
        }
        return ['items' => $items, 'total' => $total];
    }

    /** @param array<string,mixed> $post */
    /**
     * Parse create/update body. When $defaults is set (update), omitted fields keep the row.
     *
     * @param array<string,mixed> $post
     * @param array{date?:string,id_operator?:int,price_col?:int,mas_max?:int,id_table?:int}|null $defaults
     * @return array{dt:int,date:string,id_operator:int,price_col:int,mas_max:int,id_table:int}
     */
    public static function dataFromPost(array $post, ?array $defaults = null): array
    {
        $date = trim((string)($post['date'] ?? ''));
        if ($date === '' && $defaults !== null) {
            $date = trim((string)($defaults['date'] ?? ''));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new InvalidArgumentException(t('workweeks.err.invalid'));
        }
        $ts = strtotime($date . ' 00:00:00');
        if ($ts === false) {
            throw new InvalidArgumentException(t('workweeks.err.invalid'));
        }
        $opRaw = $post['id_operator'] ?? null;
        $op = ($opRaw === null || $opRaw === '') && $defaults !== null
            ? (int)($defaults['id_operator'] ?? 0)
            : (int)$opRaw;
        if ($op < 1) {
            throw new InvalidArgumentException(t('workweeks.err.invalid'));
        }
        $priceCol = array_key_exists('price_col', $post)
            ? (int)$post['price_col']
            : (int)($defaults['price_col'] ?? 1);
        $masMax = array_key_exists('mas_max', $post)
            ? (int)$post['mas_max']
            : (int)($defaults['mas_max'] ?? 1);
        $tableRaw = array_key_exists('id_table', $post)
            ? (int)$post['id_table']
            : (int)($defaults['id_table'] ?? 0);
        $branchRaw = array_key_exists('id_branch', $post)
            ? (int)$post['id_branch']
            : (array_key_exists('id_branch', $defaults ?? []) ? (int)$defaults['id_branch'] : null);
        return [
            'dt' => (int)$ts,
            'date' => $date,
            'id_operator' => $op,
            'price_col' => self::normalizePriceCol($priceCol),
            'mas_max' => max(1, min(9, $masMax)),
            // 0 = unassigned; positive ids still go through catalog normalize.
            'id_table' => $tableRaw > 0 ? self::normalizeTableId($tableRaw) : 0,
            'id_branch' => self::resolveWriteBranchId($branchRaw, $op),
        ];
    }

    /**
     * @param array{dt:int,id_operator:int,price_col:int,mas_max:int,id_table:int,id_branch?:int} $data
     */
    public static function createFromForm(array $data): int
    {
        if (!self::canAssignOperator((int)$data['id_operator'])) {
            throw new RuntimeException(t('workweeks.err.no_assign'));
        }
        $existing = self::findByDayOperator((int)$data['dt'], (int)$data['id_operator']);
        if ($existing) {
            throw new RuntimeException(t('workweeks.err.duplicate'));
        }
        $id = self::assign(
            (int)$data['dt'],
            (int)$data['id_operator'],
            (int)$data['price_col'],
            (int)$data['mas_max'],
            (int)$data['id_table'],
            isset($data['id_branch']) ? (int)$data['id_branch'] : null
        );
        self::logChangeHtml(self::buildLogLine('add', [
            'id_operator' => (int)$data['id_operator'],
            'dt' => (int)$data['dt'],
            'price_col' => (int)$data['price_col'],
        ]));
        if ($id > 0 && class_exists('GcalSyncService', false)) {
            GcalSyncService::maybeEnqueueKind('availability', $id, 'create', (int)$data['id_operator']);
        }
        return $id;
    }

    /**
     * @param array{dt:int,id_operator:int,price_col:int,mas_max:int,id_table:int} $data
     */
    public static function updateFromForm(int $id, array $data): void
    {
        $row = self::find($id);
        if (!$row) {
            throw new RuntimeException(t('workweeks.err.not_found'));
        }
        if (!self::canAssignOperator((int)$row['id_operator'])
            || !self::canAssignOperator((int)$data['id_operator'])
        ) {
            throw new RuntimeException(t('workweeks.err.no_assign'));
        }
        $dup = self::findByDayOperator((int)$data['dt'], (int)$data['id_operator']);
        if ($dup && (int)$dup['id'] !== $id) {
            throw new RuntimeException(t('workweeks.err.duplicate'));
        }

        $newBranch = array_key_exists('id_branch', $data)
            ? self::resolveWriteBranchId((int)$data['id_branch'], (int)$data['id_operator'])
            : (int)($row['id_branch'] ?? 0);
        $changed = (int)$row['dt'] !== (int)$data['dt']
            || (int)$row['id_operator'] !== (int)$data['id_operator']
            || (int)$row['price_col'] !== (int)$data['price_col']
            || (int)$row['mas_max'] !== (int)$data['mas_max']
            || (int)$row['id_table'] !== (int)$data['id_table']
            || (int)($row['id_branch'] ?? 0) !== $newBranch;

        if (self::hasBranchCol()) {
            $st = Database::pdo()->prepare(
                'UPDATE base_workweeks
                 SET ID_OPERATOR = ?, DT = ?, PRICE_COL = ?, MAS_MAX = ?, ID_TABLE = ?, ID_BRANCH = ?
                 WHERE ID = ?'
            );
            $st->execute([
                (int)$data['id_operator'],
                (int)$data['dt'],
                (int)$data['price_col'],
                (int)$data['mas_max'],
                (int)$data['id_table'],
                $newBranch,
                $id,
            ]);
        } else {
            $st = Database::pdo()->prepare(
                'UPDATE base_workweeks
                 SET ID_OPERATOR = ?, DT = ?, PRICE_COL = ?, MAS_MAX = ?, ID_TABLE = ?
                 WHERE ID = ?'
            );
            $st->execute([
                (int)$data['id_operator'],
                (int)$data['dt'],
                (int)$data['price_col'],
                (int)$data['mas_max'],
                (int)$data['id_table'],
                $id,
            ]);
        }
        self::clearShiftsCache();

        if ($changed) {
            $bits = [];
            if ((int)$row['id_operator'] !== (int)$data['id_operator']
                || (int)$row['dt'] !== (int)$data['dt']
            ) {
                $bits[] = self::buildLogLine('remove', [
                    'id_operator' => (int)$row['id_operator'],
                    'dt' => (int)$row['dt'],
                ]);
                $bits[] = self::buildLogLine('add', [
                    'id_operator' => (int)$data['id_operator'],
                    'dt' => (int)$data['dt'],
                    'price_col' => (int)$data['price_col'],
                ]);
            } else {
                if ((int)$row['price_col'] !== (int)$data['price_col']) {
                    $bits[] = self::buildLogLine('price', [
                        'id_operator' => (int)$data['id_operator'],
                        'dt' => (int)$data['dt'],
                        'from' => (int)$row['price_col'],
                        'to' => (int)$data['price_col'],
                    ]);
                }
                if ((int)$row['mas_max'] !== (int)$data['mas_max']
                    || (int)$row['id_table'] !== (int)$data['id_table']
                ) {
                    $bits[] = self::buildLogLine('update', [
                        'id_operator' => (int)$data['id_operator'],
                        'dt' => (int)$data['dt'],
                        'price_col' => (int)$data['price_col'],
                        'mas_max' => (int)$data['mas_max'],
                        'id_table' => (int)$data['id_table'],
                    ]);
                }
            }
            if ($bits !== []) {
                self::logChangeHtml(implode('<br>', $bits));
            }
        }
    }

    /** @param list<int> $ids */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || !Database::tableExists('base_workweeks')) {
            return 0;
        }
        $done = 0;
        $logBits = [];
        foreach ($ids as $id) {
            $row = self::find($id);
            if (!$row) {
                continue;
            }
            if (!self::canAssignOperator((int)$row['id_operator'])) {
                continue;
            }
            if (class_exists('GcalSyncRepository', false)) {
                GcalSyncRepository::enqueueKind('availability', $id, 'delete', (int)$row['id_operator'], true);
            }
            self::delete($id);
            $logBits[] = self::buildLogLine('remove', [
                'id_operator' => (int)$row['id_operator'],
                'dt' => (int)$row['dt'],
            ]);
            $done++;
        }
        if ($logBits !== []) {
            self::logChangeHtml(implode('<br>', $logBits));
        }
        return $done;
    }

    public static function commentsLoggingAvailable(): bool
    {
        return ModuleManager::isEnabled('comments')
            && class_exists('CommentsRepository', false)
            && Database::tableExists('base_comments');
    }

    /**
     * Target news/ticket for schedule-change comments (cfg/modules/workweeks.ini schedule_news_id).
     */
    public static function scheduleNewsId(): int
    {
        if (!self::commentsLoggingAvailable()) {
            return 0;
        }
        return max(0, (int)Config::get('workweeks', 'schedule_news_id', 0));
    }

    public static function setScheduleNewsId(int $newsId): void
    {
        Config::set('workweeks', 'schedule_news_id', (string)max(0, $newsId));
    }

    /**
     * Leaf news/tickets for the schedule-log target picker.
     *
     * @return array<int,string> id => label
     */
    public static function scheduleNewsOptions(int $includeId = 0, int $limit = 200): array
    {
        if (!Database::tableExists('base_news')) {
            return [];
        }
        $limit = max(1, min(500, $limit));
        $out = [];
        $rows = Database::pdo()->query(
            'SELECT ID, NAME, TYPE, DT FROM base_news
             WHERE DISABLED = 0 AND HAS_CHILDREN = 0 AND TYPE IN (1, 2)
             ORDER BY DT DESC, ID DESC
             LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            $id = (int)$r['ID'];
            $out[$id] = self::scheduleNewsOptionLabel(
                $id,
                (string)($r['NAME'] ?? ''),
                (int)($r['TYPE'] ?? 0),
                (int)($r['DT'] ?? 0)
            );
        }
        if ($includeId > 0 && !isset($out[$includeId])) {
            $row = class_exists('NewsRepository', false) ? NewsRepository::find($includeId) : null;
            if ($row && (int)($row['HAS_CHILDREN'] ?? 0) === 0 && (int)($row['DISABLED'] ?? 0) === 0) {
                $out[$includeId] = self::scheduleNewsOptionLabel(
                    $includeId,
                    (string)($row['NAME'] ?? ''),
                    (int)($row['TYPE'] ?? 0),
                    (int)($row['DT'] ?? 0)
                );
            } else {
                $out[$includeId] = '#' . $includeId;
            }
        }
        return $out;
    }

    private static function scheduleNewsOptionLabel(int $id, string $name, int $type, int $dt): string
    {
        $name = trim($name);
        if ($name === '') {
            $name = '#' . $id;
        }
        $typeLabel = class_exists('NewsRepository', false)
            ? NewsRepository::typeLabel($type)
            : ('#' . $type);
        $when = $dt > 0 ? date('d.m.Y', $dt) : '';
        $bits = [$typeLabel, $name];
        if ($when !== '') {
            $bits[] = $when;
        }
        return '#' . $id . ' — ' . implode(' · ', $bits);
    }

    /**
     * Oper hard-coded adminWorkTime windows (PRICE_COL 1..5 factory defaults).
     *
     * @return array<int,array{start:string,end:string,label:string}>
     */
    public static function defaultShiftWindows(): array
    {
        return [
            1 => ['start' => '00:00', 'end' => '15:30', 'label' => 'I'],
            2 => ['start' => '15:30', 'end' => '23:59', 'label' => 'II'],
            3 => ['start' => '00:00', 'end' => '23:59', 'label' => 'I+II'],
            4 => ['start' => '09:30', 'end' => '17:00', 'label' => 'IV'],
            5 => ['start' => '14:00', 'end' => '21:30', 'label' => 'V'],
        ];
    }

    /**
     * Configured shift lane ids (PRICE_COL). Empty/missing → factory 1..5.
     *
     * @return list<int>
     */
    public static function shiftIds(): array
    {
        $raw = trim((string)Config::get('workweeks', 'shift_ids', ''));
        if ($raw === '') {
            return array_keys(self::defaultShiftWindows());
        }
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $n = (int)trim($part);
            if ($n >= 1 && $n <= 99) {
                $ids[$n] = $n;
            }
        }
        if ($ids === []) {
            return array_keys(self::defaultShiftWindows());
        }
        $list = array_values($ids);
        sort($list, SORT_NUMERIC);
        return $list;
    }

    /**
     * Configurable shift windows (cfg/modules/workweeks.ini). Extensible beyond 1..5.
     *
     * @return array<int,array{start:string,end:string,label:string}>
     */
    public static function shiftWindows(): array
    {
        $defaults = self::defaultShiftWindows();
        $out = [];
        foreach (self::shiftIds() as $n) {
            $def = $defaults[$n] ?? ['start' => '10:00', 'end' => '18:00', 'label' => (string)$n];
            $start = trim((string)Config::get('workweeks', 'shift_' . $n . '_start', $def['start']));
            $end = trim((string)Config::get('workweeks', 'shift_' . $n . '_end', $def['end']));
            $label = trim((string)Config::get('workweeks', 'shift_' . $n . '_label', $def['label']));
            $out[$n] = [
                'start' => self::normalizeTimeHm($start, $def['start']),
                'end' => self::normalizeTimeHm($end, $def['end']),
                'label' => $label !== '' ? mb_substr($label, 0, 16) : $def['label'],
            ];
        }
        return $out;
    }

    /** Map PRICE_COL to a known lane (orphan ids kept; invalid → first catalog id). */
    public static function normalizePriceCol(int $priceCol): int
    {
        $windows = self::shiftWindows();
        if ($priceCol >= 1 && isset($windows[$priceCol])) {
            return $priceCol;
        }
        if ($priceCol >= 1) {
            // Historical orphan still stored on base_workweeks — keep as-is.
            return $priceCol;
        }
        $ids = array_keys($windows);
        return $ids !== [] ? (int)$ids[0] : 1;
    }

    public static function shiftLabel(int $priceCol): string
    {
        $priceCol = max(1, $priceCol);
        $w = self::shiftWindows();
        return (string)($w[$priceCol]['label'] ?? (string)$priceCol);
    }

    /**
     * Payroll units for LOSS_FIX (and similar): single lane = 1, composite covering ≥2 shorter lanes = 2.
     * Override per slot via cfg workweeks.shift_N_units (no PRICE_COL hardcode).
     */
    public static function shiftPayUnits(int $priceCol): float
    {
        $priceCol = max(1, $priceCol);
        if (isset(self::$payUnitsCache[$priceCol])) {
            return self::$payUnitsCache[$priceCol];
        }
        $cfg = trim((string)Config::get('workweeks', 'shift_' . $priceCol . '_units', ''));
        if ($cfg !== '') {
            $u = (float)str_replace(',', '.', $cfg);
            return self::$payUnitsCache[$priceCol] = ($u > 0.0 ? $u : 0.0);
        }
        $windows = self::shiftWindows();
        $self = $windows[$priceCol] ?? null;
        if ($self === null) {
            return self::$payUnitsCache[$priceCol] = 1.0;
        }
        $selfStart = self::hmToMinutes((string)$self['start']);
        $selfEnd = self::hmToMinutes((string)$self['end']);
        $selfDur = $selfEnd - $selfStart;
        if ($selfDur <= 0) {
            return self::$payUnitsCache[$priceCol] = 1.0;
        }
        // Composite (e.g. I+II): window fully contains ≥2 shorter sibling windows.
        $covered = 0;
        foreach ($windows as $n => $other) {
            if ((int)$n === $priceCol) {
                continue;
            }
            $os = self::hmToMinutes((string)$other['start']);
            $oe = self::hmToMinutes((string)$other['end']);
            $otherDur = $oe - $os;
            if ($otherDur <= 0 || $otherDur >= $selfDur) {
                continue;
            }
            if ($selfStart <= $os && $selfEnd >= $oe) {
                $covered++;
            }
        }
        return self::$payUnitsCache[$priceCol] = ($covered >= 2 ? 2.0 : 1.0);
    }

    /**
     * Absolute start/end timestamps for a PRICE_COL on a calendar day (00:00 of day).
     * Unknown/orphan lane → null (callers fall back to salon hours only).
     *
     * @return array{start:int,end:int,label:string}|null
     */
    public static function shiftRangeForDay(int $dayStart, int $priceCol): ?array
    {
        if ($dayStart <= 0 || $priceCol < 1) {
            return null;
        }
        $w = self::shiftWindows()[$priceCol] ?? null;
        if ($w === null) {
            return null;
        }
        $y = (int)date('Y', $dayStart);
        $m = (int)date('n', $dayStart);
        $d = (int)date('j', $dayStart);
        [$sh, $sm] = array_map('intval', explode(':', $w['start']));
        [$eh, $em] = array_map('intval', explode(':', $w['end']));
        $start = (int)mktime($sh, $sm, 0, $m, $d, $y);
        $end = (int)mktime($eh, $em, 0, $m, $d, $y);
        if ($end < $start) {
            $end = $start;
        }
        return ['start' => $start, 'end' => $end, 'label' => (string)$w['label']];
    }

    /**
     * Staff on shift at $ts: day row in base_workweeks, shift window from PRICE_COL, user status in $statusIds.
     * Several matches: role order in $statusIds is the priority (earlier role wins), then the shortest shift
     * window, then the lowest operator id.
     *
     * @param list<int> $statusIds role ids (base_users.ID_STATUS) in priority order; empty list → null
     * @return array{id:int,name:string,price_col:int,start:int,end:int}|null
     */
    public static function onDutyAt(int $ts, array $statusIds): ?array
    {
        $statusIds = array_values(array_unique(array_filter(array_map('intval', $statusIds), static fn (int $v): bool => $v > 0)));
        $rank = array_flip($statusIds);
        if ($ts <= 0 || $statusIds === []
            || !Database::tableExists('base_workweeks')
            || !Database::tableExists('base_users')
        ) {
            return null;
        }
        $dayStart = (int)strtotime(date('Y-m-d', $ts) . ' 00:00:00');
        $in = implode(',', array_fill(0, count($statusIds), '?'));
        $st = Database::pdo()->prepare(
            "SELECT w.ID_OPERATOR AS id, w.PRICE_COL AS price_col, u.ID_STATUS AS status_id,
                    COALESCE(NULLIF(u.name, ''), u.login) AS name
             FROM base_workweeks w
             INNER JOIN base_users u ON u.id = w.ID_OPERATOR
             WHERE w.DT = ? AND u.ID_STATUS IN ($in) AND u.enabled = '1'
             ORDER BY w.ID_OPERATOR ASC"
        );
        $st->execute(array_merge([$dayStart], $statusIds));
        $best = null;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $range = self::shiftRangeForDay($dayStart, (int)$row['price_col']);
            if ($range === null || $ts < $range['start'] || $ts > $range['end']) {
                continue;
            }
            $len = $range['end'] - $range['start'];
            $pri = (int)($rank[(int)$row['status_id']] ?? 999);
            if ($best === null || $pri < $best['pri'] || ($pri === $best['pri'] && $len < $best['len'])) {
                $best = [
                    'pri' => $pri,
                    'len' => $len,
                    'id' => (int)$row['id'],
                    'name' => (string)$row['name'],
                    'price_col' => (int)$row['price_col'],
                    'start' => $range['start'],
                    'end' => $range['end'],
                ];
            }
        }
        if ($best === null) {
            return null;
        }
        unset($best['len'], $best['pri']);

        return $best;
    }

    /**
     * @param array<int,array{start?:string,end?:string,label?:string}> $windows
     */
    public static function setShiftWindows(array $windows): void
    {
        $defaults = self::defaultShiftWindows();
        $clean = [];
        foreach ($windows as $id => $row) {
            $n = (int)$id;
            if ($n < 1 || $n > 99 || !is_array($row)) {
                continue;
            }
            $def = $defaults[$n] ?? ['start' => '10:00', 'end' => '18:00', 'label' => (string)$n];
            $start = self::normalizeTimeHm((string)($row['start'] ?? ''), $def['start']);
            $end = self::normalizeTimeHm((string)($row['end'] ?? ''), $def['end']);
            $label = trim((string)($row['label'] ?? $def['label']));
            if ($label === '') {
                $label = $def['label'];
            }
            $clean[$n] = [
                'start' => $start,
                'end' => $end,
                'label' => mb_substr($label, 0, 16),
            ];
        }
        if ($clean === []) {
            $clean = $defaults;
        }
        ksort($clean, SORT_NUMERIC);
        self::$payUnitsCache = [];
        Config::set('workweeks', 'shift_ids', implode(',', array_keys($clean)));
        foreach ($clean as $n => $row) {
            Config::set('workweeks', 'shift_' . $n . '_start', $row['start']);
            Config::set('workweeks', 'shift_' . $n . '_end', $row['end']);
            Config::set('workweeks', 'shift_' . $n . '_label', $row['label']);
        }
    }

    /** Next free PRICE_COL id for a custom lane (max existing + 1, capped at 99). */
    public static function nextShiftId(): int
    {
        $ids = self::shiftIds();
        $max = $ids !== [] ? max($ids) : 0;
        return min(99, max(1, $max + 1));
    }

    /**
     * Status DEFAULT_PRICE_COL for operator (0 = catalog lane I).
     */
    public static function defaultPriceColForOperator(int $operatorId): int
    {
        if ($operatorId < 1
            || !Database::tableExists('base_users')
            || !Database::tableExists('base_admin_statuses')
            || !Database::columnExists('base_admin_statuses', 'DEFAULT_PRICE_COL')
        ) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(st.DEFAULT_PRICE_COL, 0) AS pc
             FROM base_users u
             LEFT JOIN base_admin_statuses st ON st.ID = u.ID_STATUS
             WHERE u.ID = ?
             LIMIT 1'
        );
        $st->execute([$operatorId]);
        $pc = (int)$st->fetchColumn();
        if ($pc < 1) {
            return 0;
        }
        $windows = self::shiftWindows();
        return isset($windows[$pc]) ? $pc : 0;
    }

    /**
     * Options for status DEFAULT_PRICE_COL select (0 = none / lane I).
     *
     * @return array<int,string>
     */
    public static function shiftOptionsForStatus(): array
    {
        $out = [0 => t('workweeks.statuses.field.DEFAULT_PRICE_COL_none')];
        foreach (self::shiftWindows() as $n => $w) {
            $out[(int)$n] = $w['label'] . ' ' . $w['start'] . '–' . $w['end'];
        }
        return $out;
    }

    private static function normalizeTimeHm(string $raw, string $fallback): string
    {
        $raw = trim($raw);
        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $raw, $m)) {
            $h = max(0, min(23, (int)$m[1]));
            $min = max(0, min(59, (int)$m[2]));
            return sprintf('%02d:%02d', $h, $min);
        }
        return $fallback;
    }

    /** Minutes from midnight for HH:MM (invalid → 0). */
    private static function hmToMinutes(string $hm): int
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($hm), $m)) {
            return 0;
        }
        return max(0, min(23, (int)$m[1])) * 60 + max(0, min(59, (int)$m[2]));
    }

    /**
     * Chip label suffix when PRICE_COL differs from role DEFAULT_PRICE_COL.
     * $defaultPriceCol 0 / missing = catalog lane I (same as status «— смена I —»).
     */
    public static function shiftChipSuffix(int $priceCol, int $defaultPriceCol = 0): string
    {
        $priceCol = self::normalizePriceCol($priceCol);
        $default = $defaultPriceCol >= 1
            ? self::normalizePriceCol($defaultPriceCol)
            : self::normalizePriceCol(1);
        if ($priceCol === $default) {
            return '';
        }
        return ' ' . self::shiftLabel($priceCol);
    }

    /**
     * Whether nazcab table (section) changes go to the schedule news log.
     * Config workweeks.log_table_changes: 1|all (default), assign (EVT_ASSIGN only), 0|off.
     */
    public static function logTableChangesMode(): string
    {
        $raw = strtolower(trim((string)Config::get('workweeks', 'log_table_changes', '1')));
        if ($raw === '0' || $raw === 'off' || $raw === 'never' || $raw === 'no') {
            return 'off';
        }
        if ($raw === 'assign' || $raw === 'evt_assign' || $raw === 'senior') {
            return 'assign';
        }
        return 'all';
    }

    public static function setLogTableChangesMode(string $mode): void
    {
        $mode = strtolower(trim($mode));
        if ($mode === '0' || $mode === 'off' || $mode === 'never' || $mode === 'no') {
            Config::set('workweeks', 'log_table_changes', 'off');
            return;
        }
        if ($mode === 'assign' || $mode === 'evt_assign' || $mode === 'senior') {
            Config::set('workweeks', 'log_table_changes', 'assign');
            return;
        }
        Config::set('workweeks', 'log_table_changes', '1');
    }

    /** Should the current actor's table change be written to the schedule log? */
    public static function shouldLogTableChange(): bool
    {
        if (self::scheduleNewsId() < 1) {
            return false;
        }
        $mode = self::logTableChangesMode();
        if ($mode === 'off') {
            return false;
        }
        if ($mode === 'assign') {
            return Auth::capability('EVT_ASSIGN');
        }
        return true;
    }

    private static function tableLogLabel(int $tableId): string
    {
        $tableId = max(0, $tableId);
        if ($tableId < 1) {
            return t('workweeks.nazcab.table_none');
        }
        if (self::tablesActive() && class_exists('TablesRepository', false)) {
            $names = TablesRepository::names(true);
            if (isset($names[$tableId]) && trim((string)$names[$tableId]) !== '') {
                return (string)$names[$tableId];
            }
        }
        return '#' . $tableId;
    }

    /**
     * @param array{id_operator?:int,dt?:int,price_col?:int,from?:int,to?:int,mas_max?:int,id_table?:int,from_table?:int,to_table?:int} $meta
     */
    private static function buildLogLine(string $kind, array $meta): string
    {
        $oid = (int)($meta['id_operator'] ?? 0);
        $badge = self::operatorLogBadge($oid);
        $date = !empty($meta['dt']) ? date('d.m.Y', (int)$meta['dt']) : '';
        if ($kind === 'add') {
            $pc = (int)($meta['price_col'] ?? 1);
            $extra = $pc > 1 ? (' (' . self::shiftLabel($pc) . ')'): '';
            return t('workweeks.log.added', ['who' => $badge, 'date' => $date]) . $extra;
        }
        if ($kind === 'remove') {
            return t('workweeks.log.removed', ['who' => $badge, 'date' => $date]);
        }
        if ($kind === 'price') {
            return t('workweeks.log.price', [
                'who' => $badge,
                'date' => $date,
                'from' => self::shiftLabel((int)($meta['from'] ?? 0)),
                'to' => self::shiftLabel((int)($meta['to'] ?? 0)),
            ]);
        }
        if ($kind === 'table') {
            return t('workweeks.log.table', [
                'who' => $badge,
                'date' => $date,
                'from' => e(self::tableLogLabel((int)($meta['from_table'] ?? 0))),
                'to' => e(self::tableLogLabel((int)($meta['to_table'] ?? $meta['id_table'] ?? 0))),
            ]);
        }
        return t('workweeks.log.updated', [
            'who' => $badge,
            'date' => $date,
            'price' => self::shiftLabel((int)($meta['price_col'] ?? 1)),
            'mas_max' => (int)($meta['mas_max'] ?? 1),
            'table' => (int)($meta['id_table'] ?? 1),
        ]);
    }

    private static function operatorLogBadge(int $operatorId): string
    {
        $card = self::staffCard($operatorId);
        $name = $card['label'] ?? ('#' . $operatorId);
        $bg = e((string)($card['bg'] ?? 'var(--bg-input)'));
        $fg = e((string)($card['fg'] ?? 'var(--text)'));
        return '<b style="background:' . $bg . ';color:' . $fg . '">' . e($name) . '</b>';
    }

    private static function logChangeHtml(string $bodyHtml, string $headerKey = 'workweeks.log.header'): void
    {
        $bodyHtml = trim($bodyHtml);
        if ($bodyHtml === '') {
            return;
        }
        $newsId = self::scheduleNewsId();
        if ($newsId < 1) {
            return;
        }
        $actor = Auth::userId();
        $actorCard = $actor > 0 ? self::staffCard($actor) : null;
        $actorName = $actorCard['label'] ?? (Auth::loginName() ?: ('#' . $actor));
        if ($headerKey === '' || !preg_match('/^workweeks\.log\.header(_[a-z0-9]+)?$/', $headerKey)) {
            $headerKey = 'workweeks.log.header';
        }
        $header = t($headerKey, ['who' => e($actorName)]);
        $text = $header . '<br>' . $bodyHtml;
        try {
            CommentsRepository::add($newsId, $actor > 0 ? $actor : 1, $text);
            // Prune logs older than ~9 months (oper behaviour).
            $cutoff = time() - (3600 * 24 * 7 * 4 * 9);
            Database::pdo()->prepare(
                'DELETE FROM base_comments WHERE ID_OBJECT = ? AND DT < ? AND PID = 0'
            )->execute([$newsId, $cutoff]);
        } catch (Throwable $e) {
            // Logging must not break schedule saves.
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listForDay(int $dayStart, ?int $branchId = null): array
    {
        if ($dayStart <= 0) {
            return [];
        }
        if (array_key_exists($dayStart, self::$dayShiftsCache)) {
            $rows = self::$dayShiftsCache[$dayStart];
        } else {
            $byDay = self::listForDayRange($dayStart, $dayStart + 86400);
            $rows = self::$dayShiftsCache[$dayStart] ?? ($byDay[$dayStart] ?? []);
        }
        return self::filterShiftRowsByBranch($rows, $branchId);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function filterShiftRowsByBranch(array $rows, ?int $branchId): array
    {
        if ($branchId === null || $branchId <= 0) {
            return $rows;
        }
        $out = [];
        foreach ($rows as $r) {
            $rb = (int)($r['id_branch'] ?? 0);
            if ($rb === $branchId) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /**
     * Shifts for [rangeStart, rangeEnd) grouped by day DT (unix midnight).
     * Request-memoized; also fills per-day cache so week footer seed reuses the week load.
     *
     * @return array<int,list<array<string,mixed>>>
     */
    public static function listForDayRange(int $rangeStart, int $rangeEnd, ?int $branchId = null): array
    {
        $out = [];
        if ($rangeStart <= 0 || $rangeEnd <= $rangeStart || !Database::tableExists('base_workweeks')) {
            return $out;
        }
        $rangeKey = $rangeStart . '|' . $rangeEnd;
        if (isset(self::$rangeShiftsCache[$rangeKey])) {
            $all = self::$rangeShiftsCache[$rangeKey];
            if ($branchId === null || $branchId <= 0) {
                return $all;
            }
            $filtered = [];
            foreach ($all as $dt => $rows) {
                $f = self::filterShiftRowsByBranch($rows, $branchId);
                if ($f !== []) {
                    $filtered[$dt] = $f;
                }
            }
            return $filtered;
        }
        // Assemble from per-day cache when week (or wider) already loaded those midnights.
        $assembled = [];
        $canAssemble = true;
        for ($ts = $rangeStart; $ts < $rangeEnd; $ts += 86400) {
            if (!array_key_exists($ts, self::$dayShiftsCache)) {
                $canAssemble = false;
                break;
            }
            if (self::$dayShiftsCache[$ts] !== []) {
                $assembled[$ts] = self::$dayShiftsCache[$ts];
            }
        }
        if ($canAssemble) {
            self::$rangeShiftsCache[$rangeKey] = $assembled;
            if ($branchId === null || $branchId <= 0) {
                return $assembled;
            }
            $filtered = [];
            foreach ($assembled as $dt => $rows) {
                $f = self::filterShiftRowsByBranch($rows, $branchId);
                if ($f !== []) {
                    $filtered[$dt] = $f;
                }
            }
            return $filtered;
        }
        $pdo = Database::pdo();
        $joins = '';
        $extra = 'NULL AS operator_name, 0 AS ID_STATUS, 0 AS assist_team, 0 AS is_hidden, NULL AS color, NULL AS color_text, 0 AS can_be_assigned_asany';
        $order = 'w.DT ASC, w.PRICE_COL ASC, w.ID ASC';
        if (Database::tableExists('base_users')) {
            $joins = ' LEFT JOIN base_users u ON u.id = w.ID_OPERATOR';
            $extra = "COALESCE(NULLIF(u.name, ''), u.login) AS operator_name,
                      COALESCE(u.ID_STATUS, 0) AS ID_STATUS,
                      COALESCE(u.ASSIST_TEAM, 0) AS assist_team,
                      COALESCE(u.IS_HIDDEN, 0) AS is_hidden,
                      u.color AS color,
                      u.color_text AS color_text,
                      0 AS can_be_assigned_asany";
            if (Database::tableExists('base_admin_statuses')
                && Database::columnExists('base_admin_statuses', 'CAN_BE_ASSIGNED_ASANY')
            ) {
                $joins .= ' LEFT JOIN base_admin_statuses st ON st.ID = u.ID_STATUS';
                $extra = "COALESCE(NULLIF(u.name, ''), u.login) AS operator_name,
                          COALESCE(u.ID_STATUS, 0) AS ID_STATUS,
                          COALESCE(u.ASSIST_TEAM, 0) AS assist_team,
                          COALESCE(u.IS_HIDDEN, 0) AS is_hidden,
                          u.color AS color,
                          u.color_text AS color_text,
                          COALESCE(st.CAN_BE_ASSIGNED_ASANY, 0) AS can_be_assigned_asany";
            }
            $asanyExpr = (
                Database::tableExists('base_admin_statuses')
                && Database::columnExists('base_admin_statuses', 'CAN_BE_ASSIGNED_ASANY')
            ) ? 'st.CAN_BE_ASSIGNED_ASANY' : '0';
            $order = "w.DT ASC,
                      CASE
                        WHEN COALESCE(u.IS_HIDDEN, 0) > 0 THEN 4
                        WHEN COALESCE(u.ASSIST_TEAM, 0) > 0 THEN 3
                        WHEN COALESCE($asanyExpr, 0) > 0 OR COALESCE(u.ID_STATUS, 0) = 2 THEN 2
                        WHEN COALESCE(u.ID_STATUS, 0) = 18 THEN 1
                        ELSE 0
                      END ASC,
                      w.PRICE_COL ASC,
                      COALESCE(NULLIF(u.name, ''), u.login) ASC,
                      w.ID ASC";
        }
        $branchSelect = self::hasBranchCol() ? 'w.ID_BRANCH AS id_branch,' : '0 AS id_branch,';
        $st = $pdo->prepare(
            "SELECT w.ID AS id, w.ID_OPERATOR AS id_operator, w.ID_OPERATOR_CREATE AS id_operator_create,
                    w.DT_CREATE AS dt_create, w.DT AS dt, w.PRICE_COL AS price_col,
                    w.ID_TABLE AS id_table, w.MAS_MAX AS mas_max, $branchSelect
                    $extra
             FROM base_workweeks w
             $joins
             WHERE w.DT >= ? AND w.DT < ?
             ORDER BY $order"
        );
        $st->execute([$rangeStart, $rangeEnd]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $dt = (int)($row['dt'] ?? 0);
            if ($dt < 1) {
                continue;
            }
            if (!isset($out[$dt])) {
                $out[$dt] = [];
            }
            $out[$dt][] = self::normalizeShiftRow($row);
        }
        for ($ts = $rangeStart; $ts < $rangeEnd; $ts += 86400) {
            self::$dayShiftsCache[$ts] = $out[$ts] ?? [];
        }
        self::$rangeShiftsCache[$rangeKey] = $out;
        if ($branchId === null || $branchId <= 0) {
            return $out;
        }
        $filtered = [];
        foreach ($out as $dt => $rows) {
            $f = self::filterShiftRowsByBranch($rows, $branchId);
            if ($f !== []) {
                $filtered[$dt] = $f;
            }
        }
        return $filtered;
    }

    /**
     * Staff who can be put on a shift (status CAN_BE_ASSIGNED / ASANY), sorted like oper.
     *
     * @return array<int,array{id:int,label:string,acronym:string,bg:string,fg:string,group:int}>
     */
    public static function listAssignableStaff(): array
    {
        if (!Database::tableExists('base_users')) {
            return [];
        }
        $pdo = Database::pdo();
        $hasStatus = Database::tableExists('base_admin_statuses')
            && Database::columnExists('base_admin_statuses', 'CAN_BE_ASSIGNED');
        $hasAsany = $hasStatus && Database::columnExists('base_admin_statuses', 'CAN_BE_ASSIGNED_ASANY');

        if ($hasStatus) {
            $asanyCol = $hasAsany ? 'COALESCE(st.CAN_BE_ASSIGNED_ASANY, 0)' : '0';
            $sql = "SELECT u.id, u.login, u.name, u.ID_STATUS, u.ASSIST_TEAM, u.IS_HIDDEN,
                           u.color, u.color_text,
                           COALESCE(st.CAN_BE_ASSIGNED, 0) AS can_be_assigned,
                           $asanyCol AS can_be_assigned_asany
                    FROM base_users u
                    LEFT JOIN base_admin_statuses st ON st.ID = u.ID_STATUS
                    WHERE u.enabled = '1'
                      AND (COALESCE(st.CAN_BE_ASSIGNED, 0) > 0 OR $asanyCol > 0)
                    ORDER BY CASE
                               WHEN COALESCE(u.IS_HIDDEN, 0) > 0 THEN 4
                               WHEN COALESCE(u.ASSIST_TEAM, 0) > 0 THEN 3
                               WHEN $asanyCol > 0 OR u.ID_STATUS = 2 THEN 2
                               WHEN u.ID_STATUS = 18 THEN 1
                               ELSE 0
                             END ASC,
                             COALESCE(NULLIF(u.name, ''), u.login) ASC
                    LIMIT 500";
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } else {
            $rows = $pdo->query(
                "SELECT id, login, name, ID_STATUS, ASSIST_TEAM, IS_HIDDEN, color, color_text,
                        1 AS can_be_assigned, 0 AS can_be_assigned_asany
                 FROM base_users WHERE enabled = '1'
                 ORDER BY COALESCE(NULLIF(name, ''), login) ASC LIMIT 500"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        $out = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            if (!self::canAssignOperator($id)) {
                continue;
            }
            $card = self::staffCardFromRow($row);
            if ($card !== null) {
                $out[$id] = $card;
            }
        }
        // Managers often lack CAN_BE_ASSIGNED on their own status — still allow self.
        $selfId = Auth::userId();
        if ($selfId > 0 && self::canAssignOperator($selfId) && !isset($out[$selfId])) {
            $self = self::staffCard($selfId);
            if ($self !== null) {
                $out[$selfId] = $self;
            }
        }
        return $out;
    }

    /**
     * Single staff card for nazop columns (enabled users only).
     *
     * @return array{id:int,label:string,acronym:string,bg:string,fg:string,group:int}|null
     */
    public static function staffCard(int $userId): ?array
    {
        if ($userId < 1 || !Database::tableExists('base_users')) {
            return null;
        }
        $hasAsany = Database::tableExists('base_admin_statuses')
            && Database::columnExists('base_admin_statuses', 'CAN_BE_ASSIGNED_ASANY');
        $asanyCol = $hasAsany ? 'COALESCE(st.CAN_BE_ASSIGNED_ASANY, 0)' : '0';
        $joins = $hasAsany
            ? ' LEFT JOIN base_admin_statuses st ON st.ID = u.ID_STATUS'
            : '';
        $st = Database::pdo()->prepare(
            "SELECT u.id, u.login, u.name, u.ID_STATUS, u.ASSIST_TEAM, u.IS_HIDDEN,
                    u.color, u.color_text, $asanyCol AS can_be_assigned_asany
             FROM base_users u
             $joins
             WHERE u.id = ? AND u.enabled = '1'
             LIMIT 1"
        );
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? self::staffCardFromRow($row) : null;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{id:int,label:string,acronym:string,bg:string,fg:string,group:int}|null
     */
    private static function staffCardFromRow(array $row): ?array
    {
        $id = (int)($row['id'] ?? 0);
        if ($id < 1) {
            return null;
        }
        $name = trim((string)($row['name'] ?? ''));
        if ($name === '') {
            $name = (string)($row['login'] ?? ('#' . $id));
        }
        $bg = trim((string)($row['color'] ?? ''));
        $fg = trim((string)($row['color_text'] ?? ''));
        return [
            'id' => $id,
            'label' => $name,
            'acronym' => class_exists('CalendarTimeline', false)
                ? CalendarTimeline::acronym($name)
                : mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8'),
            'bg' => $bg !== '' ? $bg : 'var(--bg-input)',
            'fg' => $fg !== '' ? $fg : 'var(--text)',
            'group' => self::shiftGroupRank($row),
        ];
    }

    /** @param array<string,mixed> $row */
    public static function shiftGroupRank(array $row): int
    {
        if ((int)($row['is_hidden'] ?? $row['IS_HIDDEN'] ?? 0) > 0) {
            return 4;
        }
        if ((int)($row['assist_team'] ?? $row['ASSIST_TEAM'] ?? 0) > 0) {
            return 3;
        }
        if ((int)($row['can_be_assigned_asany'] ?? 0) > 0
            || (int)($row['ID_STATUS'] ?? 0) === 2
        ) {
            return 2;
        }
        if ((int)($row['ID_STATUS'] ?? 0) === 18) {
            return 1;
        }
        return 0;
    }

    /** @param array<string,mixed> $row */
    private static function normalizeShiftRow(array $row): array
    {
        $name = (string)($row['operator_name'] ?? '');
        $group = self::shiftGroupRank([
            'is_hidden' => $row['is_hidden'] ?? 0,
            'assist_team' => $row['assist_team'] ?? 0,
            'can_be_assigned_asany' => $row['can_be_assigned_asany'] ?? 0,
            'ID_STATUS' => $row['ID_STATUS'] ?? 0,
        ]);
        return [
            'id' => (int)$row['id'],
            'id_operator' => (int)$row['id_operator'],
            'id_operator_create' => (int)$row['id_operator_create'],
            'dt_create' => (int)$row['dt_create'],
            'dt' => (int)$row['dt'],
            'price_col' => (int)$row['price_col'],
            'id_table' => (int)$row['id_table'],
            'mas_max' => (int)$row['mas_max'],
            'id_branch' => (int)($row['id_branch'] ?? 0),
            'operator_name' => $name,
            'ID_STATUS' => (int)($row['ID_STATUS'] ?? 0),
            'assist_team' => (int)($row['assist_team'] ?? 0),
            'is_hidden' => (int)($row['is_hidden'] ?? 0),
            'can_be_assigned_asany' => (int)($row['can_be_assigned_asany'] ?? 0),
            'color' => (string)($row['color'] ?? ''),
            'color_text' => (string)($row['color_text'] ?? ''),
            'group' => $group,
        ];
    }

    /**
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>|null
     */
    public static function forAgent(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        if (isset($row['dt']) && !isset($row['date'])) {
            $row['date'] = date('Y-m-d', (int)$row['dt']);
        }
        $pc = self::normalizePriceCol((int)($row['price_col'] ?? 1));
        $row['price_col'] = $pc;
        $row['shift_label'] = self::shiftLabel($pc);
        $dayStart = (int)($row['dt'] ?? 0);
        if ($dayStart > 0) {
            $range = self::shiftRangeForDay($dayStart, $pc);
            if ($range !== null) {
                $row['shift_start'] = $range['start'];
                $row['shift_end'] = $range['end'];
                $row['shift_start_hm'] = date('H:i', $range['start']);
                $row['shift_end_hm'] = date('H:i', $range['end']);
            }
        } else {
            $w = self::shiftWindows()[$pc] ?? null;
            if ($w !== null) {
                $row['shift_start_hm'] = $w['start'];
                $row['shift_end_hm'] = $w['end'];
            }
        }
        $opName = trim((string)($row['operator_name'] ?? ''));
        if ($opName === '') {
            $opId = (int)($row['id_operator'] ?? 0);
            if ($opId > 0 && class_exists('UsersRepository', false)) {
                $label = trim(UsersRepository::nameById($opId));
                if ($label !== '' && $label !== '—' && !preg_match('/^#\d+$/', $label)) {
                    $opName = $label;
                    $row['operator_name'] = $opName;
                }
            }
        }
        if ($opName !== '') {
            $row['operator_acronym'] = class_exists('UsersRepository', false)
                ? UsersRepository::shortName($opName)
                : (class_exists('CalendarTimeline', false) ? CalendarTimeline::acronym($opName) : '');
        } else {
            $row['operator_acronym'] = '';
        }
        return $row;
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public static function listForAgent(array $items): array
    {
        $out = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $normalized = self::forAgent($row);
            if ($normalized !== null) {
                $out[] = $normalized;
            }
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_workweeks')) {
            return null;
        }
        $branchCol = self::hasBranchCol() ? ', ID_BRANCH AS id_branch' : ', 0 AS id_branch';
        $st = Database::pdo()->prepare(
            "SELECT ID AS id, ID_OPERATOR AS id_operator, ID_OPERATOR_CREATE AS id_operator_create,
                    DT_CREATE AS dt_create, DT AS dt, PRICE_COL AS price_col,
                    ID_TABLE AS id_table, MAS_MAX AS mas_max$branchCol
             FROM base_workweeks WHERE ID = ? LIMIT 1"
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function findByDayOperator(int $dayStart, int $operatorId): ?array
    {
        if ($dayStart <= 0 || $operatorId < 1 || !Database::tableExists('base_workweeks')) {
            return null;
        }
        $branchCol = self::hasBranchCol() ? ', ID_BRANCH AS id_branch' : ', 0 AS id_branch';
        $st = Database::pdo()->prepare(
            "SELECT ID AS id, ID_OPERATOR AS id_operator, PRICE_COL AS price_col,
                    ID_TABLE AS id_table, MAS_MAX AS mas_max$branchCol
             FROM base_workweeks WHERE DT = ? AND ID_OPERATOR = ? LIMIT 1"
        );
        $st->execute([$dayStart, $operatorId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function assign(int $dayStart, int $operatorId, int $priceCol = 1, int $masMax = 1, int $idTable = 0, ?int $branchId = null): int
    {
        if ($dayStart <= 0 || $operatorId < 1) {
            throw new InvalidArgumentException(t('workweeks.err.invalid'));
        }
        $resolvedBranch = self::resolveWriteBranchId($branchId, $operatorId);
        $existing = self::findByDayOperator($dayStart, $operatorId);
        if ($existing) {
            self::update((int)$existing['id'], $priceCol, $masMax, $idTable, $resolvedBranch);
            return (int)$existing['id'];
        }
        $priceCol = self::normalizePriceCol($priceCol);
        $masMax = max(1, $masMax);
        // 0 = unassigned (nazcab «К+С»). Do not coerce to table #1 (о1).
        $idTable = max(0, $idTable);
        if (self::hasBranchCol()) {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_workweeks
                 (ID_OPERATOR, ID_OPERATOR_CREATE, DT_CREATE, DT, PRICE_COL, ID_TABLE, MAS_MAX, ID_BRANCH)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $operatorId,
                Auth::userId(),
                time(),
                $dayStart,
                $priceCol,
                $idTable,
                $masMax,
                $resolvedBranch,
            ]);
        } else {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_workweeks
                 (ID_OPERATOR, ID_OPERATOR_CREATE, DT_CREATE, DT, PRICE_COL, ID_TABLE, MAS_MAX)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $operatorId,
                Auth::userId(),
                time(),
                $dayStart,
                $priceCol,
                $idTable,
                $masMax,
            ]);
        }
        self::clearShiftsCache();
        return (int)Database::pdo()->lastInsertId();
    }

    public static function update(int $id, int $priceCol, int $masMax, int $idTable = 0, ?int $branchId = null): void
    {
        if ($id < 1) {
            return;
        }
        if ($branchId !== null && self::hasBranchCol()) {
            $st = Database::pdo()->prepare(
                'UPDATE base_workweeks SET PRICE_COL = ?, MAS_MAX = ?, ID_TABLE = ?, ID_BRANCH = ? WHERE ID = ?'
            );
            $st->execute([
                self::normalizePriceCol($priceCol),
                max(1, $masMax),
                max(0, $idTable),
                max(0, $branchId),
                $id,
            ]);
        } else {
            $st = Database::pdo()->prepare(
                'UPDATE base_workweeks SET PRICE_COL = ?, MAS_MAX = ?, ID_TABLE = ? WHERE ID = ?'
            );
            $st->execute([
                self::normalizePriceCol($priceCol),
                max(1, $masMax),
                max(0, $idTable),
                $id,
            ]);
        }
        self::clearShiftsCache();
    }

    public static function delete(int $id): void
    {
        if ($id < 1 || !Database::tableExists('base_workweeks')) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_workweeks WHERE ID = ?')->execute([$id]);
        self::clearShiftsCache();
    }

    /** Drop request-memoized shift lists after writes. */
    private static function clearShiftsCache(): void
    {
        self::$rangeShiftsCache = [];
        self::$dayShiftsCache = [];
    }

    public static function canAssign(): bool
    {
        if (!Auth::can('workweeks.edit')) {
            return false;
        }
        return self::hasAssignCapability();
    }

    public static function canAssignOperator(int $operatorId): bool
    {
        if (!self::canAssign()) {
            return false;
        }
        if (Auth::capability('EVT_ASSIGN')) {
            return $operatorId > 0;
        }
        return $operatorId === Auth::userId();
    }

    /** EVT_ASSIGN (colleagues) or EVT_ASSIGN_MY (self only). */
    public static function hasAssignCapability(): bool
    {
        if (Auth::capability('EVT_ASSIGN')) {
            return true;
        }
        return !empty(Auth::statusFlags()['EVT_ASSIGN_MY']);
    }

    public static function nazcabBadgesAvailable(): bool
    {
        return class_exists('BadgeAssignmentsRepository', false)
            && ModuleManager::isEnabled('audio')
            && Database::tableExists('base_badge_assignments');
    }

    /**
     * Nazcab (tables/badges) gate — independent of EVT_ASSIGN (shift schedule stays senior-only).
     * Ordinary admins: tables.view and/or audio.view|audio.badges; seniors may use workweeks.edit.
     */
    public static function canNazcab(): bool
    {
        if (self::tablesActive() && Auth::can('tables.view')) {
            return true;
        }
        if (self::nazcabBadgesAvailable()
            && (Auth::can('audio.badges') || Auth::can('audio.view'))
        ) {
            return true;
        }
        // Fallback for staff who manage shifts but may lack tables.view.
        return Auth::can('workweeks.edit') && self::hasAssignCapability();
    }

    /**
     * Multi-day nazcab (badges ahead / «all» axis). Ordinary admins without EVT_ASSIGN: today only.
     */
    public static function canNazcabPeriod(): bool
    {
        return self::canNazcab() && Auth::capability('EVT_ASSIGN');
    }

    /** Who may appear / be saved in nazcab — any on-shift operator (not EVT_ASSIGN-scoped). */
    public static function canNazcabOperator(int $operatorId): bool
    {
        return self::canNazcab() && $operatorId > 0;
    }

    /** Shared day URL helper for embeds and standalone UI. */
    public static function dayUrl(string $date, string $base = '/workweeks/day'): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }
        return rtrim($base, '/') . '/' . $date;
    }

    /**
     * Handle assign/update/delete POST for a day. Returns flash message or throws.
     *
     * @return string flash message key resolved text
     */
    public static function handleDayPost(int $dayStart, array $post): string
    {
        $action = (string)($post['shift_action'] ?? '');
        if ($action === 'add') {
            $op = (int)($post['id_operator'] ?? 0);
            if (!self::canAssignOperator($op)) {
                throw new RuntimeException(t('workweeks.err.no_assign'));
            }
            $pc = (int)($post['price_col'] ?? 1);
            $mm = (int)($post['mas_max'] ?? 1);
            $tid = (int)($post['id_table'] ?? 0);
            $before = self::findByDayOperator($dayStart, $op);
            self::assign($dayStart, $op, $pc, $mm, $tid);
            if (!$before) {
                self::logChangeHtml(self::buildLogLine('add', [
                    'id_operator' => $op,
                    'dt' => $dayStart,
                    'price_col' => self::normalizePriceCol($pc),
                ]));
            } elseif ((int)$before['price_col'] !== self::normalizePriceCol($pc)) {
                self::logChangeHtml(self::buildLogLine('price', [
                    'id_operator' => $op,
                    'dt' => $dayStart,
                    'from' => (int)$before['price_col'],
                    'to' => self::normalizePriceCol($pc),
                ]));
            }
            return t('workweeks.msg.saved');
        }
        if ($action === 'update') {
            $sid = (int)($post['shift_id'] ?? 0);
            $row = self::find($sid);
            if (!$row || (int)$row['dt'] !== $dayStart) {
                throw new RuntimeException(t('workweeks.err.not_found'));
            }
            if (!self::canAssignOperator((int)$row['id_operator'])) {
                throw new RuntimeException(t('workweeks.err.no_assign'));
            }
            $pc = self::normalizePriceCol((int)($post['price_col'] ?? 1));
            $mm = max(1, (int)($post['mas_max'] ?? 1));
            // Allow 0 (unassigned); only coerce when a positive id is posted.
            $tidRaw = (int)($post['id_table'] ?? 0);
            $tid = $tidRaw > 0 ? self::normalizeTableId($tidRaw) : 0;
            $bits = [];
            if ((int)$row['price_col'] !== $pc) {
                $bits[] = self::buildLogLine('price', [
                    'id_operator' => (int)$row['id_operator'],
                    'dt' => $dayStart,
                    'from' => (int)$row['price_col'],
                    'to' => $pc,
                ]);
            } elseif ((int)$row['mas_max'] !== $mm || (int)$row['id_table'] !== $tid) {
                $bits[] = self::buildLogLine('update', [
                    'id_operator' => (int)$row['id_operator'],
                    'dt' => $dayStart,
                    'price_col' => $pc,
                    'mas_max' => $mm,
                    'id_table' => $tid,
                ]);
            }
            self::update($sid, $pc, $mm, $tid);
            if ($bits !== []) {
                self::logChangeHtml(implode('<br>', $bits));
            }
            return t('workweeks.msg.saved');
        }
        if ($action === 'delete') {
            $sid = (int)($post['shift_id'] ?? 0);
            $row = self::find($sid);
            if (!$row || (int)$row['dt'] !== $dayStart) {
                throw new RuntimeException(t('workweeks.err.not_found'));
            }
            if (!self::canAssignOperator((int)$row['id_operator'])) {
                throw new RuntimeException(t('workweeks.err.no_assign'));
            }
            self::delete($sid);
            self::logChangeHtml(self::buildLogLine('remove', [
                'id_operator' => (int)$row['id_operator'],
                'dt' => $dayStart,
            ]));
            return t('workweeks.msg.deleted');
        }
        throw new RuntimeException(t('workweeks.err.invalid'));
    }

    /**
     * Oper-style matrix: days × operators with current assignments.
     *
     * @param list<int> $operatorIds
     * @return array{
     *   days:list<array{ts:int,date:string,label:string,weekday:string,is_weekend:bool}>,
     *   operators:array<int,array{id:int,label:string,acronym:string,bg:string,fg:string}>,
     *   assigned:array<string,array<int,array{price_col:int,mas_max:int}>>,
     *   day_price:array<string,int>,
     *   day_mas_max:array<string,int>
     * }
     */
    public static function nazopMatrix(int $startTs, int $dayCount, array $operatorIds): array
    {
        $dayCount = max(1, min(120, $dayCount));
        $startTs = (int)strtotime(date('Y-m-d 00:00:00', $startTs));
        $ops = [];
        $assignable = self::listAssignableStaff();
        foreach ($operatorIds as $oid) {
            $oid = (int)$oid;
            if ($oid < 1 || !self::canAssignOperator($oid)) {
                continue;
            }
            if (isset($assignable[$oid])) {
                $ops[$oid] = $assignable[$oid];
                continue;
            }
            // Explicit column request (e.g. +self) even if not in CAN_BE_ASSIGNED pool.
            $card = self::staffCard($oid);
            if ($card !== null) {
                $ops[$oid] = $card;
            }
        }
        // Do not auto-expand to all staff — caller picks columns (oper userManage).

        $days = [];
        $endTs = $startTs + ($dayCount * 86400);
        $assigned = [];
        $dayPrice = [];
        $dayMasMax = [];

        // Load assignments for the day range (all ops), then filter display columns.
        if (Database::tableExists('base_workweeks')) {
            $where = 'DT >= ? AND DT < ?';
            $params = [$startTs, $endTs];
            if (self::hasBranchCol() && class_exists('BranchContext', false) && BranchContext::isActive()) {
                $bf = BranchContext::sqlFilter('ID_BRANCH', null, false);
                if ($bf['sql'] !== '') {
                    $where .= ' AND ' . $bf['sql'];
                    foreach ($bf['params'] as $bp) {
                        $params[] = $bp;
                    }
                }
            }
            $st = Database::pdo()->prepare(
                "SELECT ID_OPERATOR AS id_operator, DT AS dt, PRICE_COL AS price_col, MAS_MAX AS mas_max
                 FROM base_workweeks
                 WHERE $where"
            );
            $st->execute($params);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $d = date('Y-m-d', (int)$row['dt']);
                $oid = (int)$row['id_operator'];
                $pc = max(1, (int)$row['price_col']);
                $mm = max(1, (int)$row['mas_max']);
                $assigned[$d][$oid] = ['price_col' => $pc, 'mas_max' => $mm];
            }
        }

        // Day-level price/mas only across visible operator columns.
        foreach ($assigned as $d => $byOp) {
            $visible = [];
            foreach ($byOp as $oid => $meta) {
                if (isset($ops[$oid])) {
                    $visible[$oid] = $meta;
                }
            }
            if ($visible === []) {
                continue;
            }
            $pc0 = null;
            $mixed = false;
            $mm0 = 1;
            foreach ($visible as $meta) {
                $pc = (int)$meta['price_col'];
                $mm0 = max($mm0, (int)$meta['mas_max']);
                if ($pc0 === null) {
                    $pc0 = $pc;
                } elseif ($pc0 !== $pc) {
                    $mixed = true;
                }
            }
            $dayPrice[$d] = $mixed ? 0 : (int)$pc0;
            $dayMasMax[$d] = $mm0;
        }

        for ($i = 0; $i < $dayCount; $i++) {
            $ts = $startTs + ($i * 86400);
            $n = (int)date('N', $ts);
            $days[] = [
                'ts' => $ts,
                'date' => date('Y-m-d', $ts),
                'label' => date('d.m.Y', $ts),
                'weekday' => class_exists('CalendarWeek', false)
                    ? CalendarWeek::weekdayShort($n)
                    : date('D', $ts),
                'is_weekend' => $n >= 6,
            ];
        }

        return [
            'days' => $days,
            'operators' => $ops,
            'assigned' => $assigned,
            'day_price' => $dayPrice,
            'day_mas_max' => $dayMasMax,
        ];
    }

    /**
     * Resolve PRICE_COL for one nazop cell.
     * Existing rows keep their PRICE_COL unless a per-op value is provided.
     * Brand-new: per-op → status DEFAULT_PRICE_COL → catalog lane I
     * (optional legacy $dayDefaultPc from API price[date] still accepted).
     *
     * @param array<int|string,int> $dayOpPrices
     * @param array<string,mixed>|null $existing
     */
    public static function resolveNazopPriceCol(
        array $dayOpPrices,
        int $operatorId,
        ?array $existing,
        int $dayDefaultPc = 1,
        int $statusDefaultPc = 0
    ): int {
        $dayDefaultPc = self::normalizePriceCol($dayDefaultPc > 0 ? $dayDefaultPc : 1);
        if (array_key_exists($operatorId, $dayOpPrices) || array_key_exists((string)$operatorId, $dayOpPrices)) {
            return self::normalizePriceCol((int)($dayOpPrices[$operatorId] ?? $dayOpPrices[(string)$operatorId]));
        }
        if ($existing !== null) {
            return self::normalizePriceCol((int)($existing['price_col'] ?? 1));
        }
        if ($statusDefaultPc >= 1) {
            return self::normalizePriceCol($statusDefaultPc);
        }
        return $dayDefaultPc;
    }

    /**
     * @param list<int> $operatorIds
     * @return array<int,int> opId → DEFAULT_PRICE_COL (0 omitted)
     */
    public static function defaultPriceColsForOperators(array $operatorIds): array
    {
        $ids = [];
        foreach ($operatorIds as $oid) {
            $oid = (int)$oid;
            if ($oid > 0) {
                $ids[$oid] = $oid;
            }
        }
        if ($ids === []
            || !Database::tableExists('base_users')
            || !Database::tableExists('base_admin_statuses')
            || !Database::columnExists('base_admin_statuses', 'DEFAULT_PRICE_COL')
        ) {
            return [];
        }
        $list = array_values($ids);
        $placeholders = implode(',', array_fill(0, count($list), '?'));
        $st = Database::pdo()->prepare(
            "SELECT u.ID AS id, COALESCE(st.DEFAULT_PRICE_COL, 0) AS pc
             FROM base_users u
             LEFT JOIN base_admin_statuses st ON st.ID = u.ID_STATUS
             WHERE u.ID IN ($placeholders)"
        );
        $st->execute($list);
        $windows = self::shiftWindows();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $pc = (int)($row['pc'] ?? 0);
            if ($pc >= 1 && isset($windows[$pc])) {
                $out[(int)$row['id']] = $pc;
            }
        }
        return $out;
    }

    /**
     * Save nazop matrix.
     * $checked[date][opId]=1, $masMax[date]=n,
     * $opPrices[date][opId]=price_col (per-operator; required from UI).
     * $prices[date] is legacy/optional API fallback for brand-new checks without op_price
     * (UI no longer sends it; falls through to status DEFAULT_PRICE_COL then lane I).
     * Existing staff PRICE_COL is never overwritten by a day-level fallback.
     *
     * @param array<string,array<int,int|true>> $checked
     * @param array<string,int> $prices legacy optional day defaults
     * @param array<string,int> $masMax
     * @param list<int> $managedOpIds operators columns in the form
     * @param array<string,array<int,int>> $opPrices
     */
    public static function saveNazopMatrix(
        array $checked,
        array $prices,
        array $masMax,
        array $managedOpIds,
        array $opPrices = []
    ): string {
        if (!self::canAssign()) {
            throw new RuntimeException(t('workweeks.err.no_assign'));
        }
        $managed = [];
        foreach ($managedOpIds as $oid) {
            $oid = (int)$oid;
            if ($oid > 0 && self::canAssignOperator($oid)) {
                $managed[$oid] = true;
            }
        }
        if ($managed === []) {
            throw new RuntimeException(t('workweeks.err.no_assign'));
        }

        $dates = [];
        foreach ([$checked, $prices, $masMax, $opPrices] as $bag) {
            foreach (array_keys($bag) as $d) {
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d)) {
                    $dates[(string)$d] = true;
                }
            }
        }

        $statusDefaults = self::defaultPriceColsForOperators(array_keys($managed));

        $logBits = [];
        foreach (array_keys($dates) as $date) {
            $ts = strtotime($date . ' 00:00:00');
            if ($ts === false) {
                continue;
            }
            $dayStart = (int)$ts;
            $dayDefaultPc = self::normalizePriceCol((int)($prices[$date] ?? 1));
            $mm = max(1, min(9, (int)($masMax[$date] ?? 1)));
            $want = [];
            foreach (($checked[$date] ?? []) as $oid => $on) {
                $oid = (int)$oid;
                if ($oid > 0 && !empty($on) && isset($managed[$oid])) {
                    $want[$oid] = true;
                }
            }
            $dayOpPrices = is_array($opPrices[$date] ?? null) ? $opPrices[$date] : [];
            foreach (array_keys($managed) as $oid) {
                $existing = self::findByDayOperator($dayStart, $oid);
                if (isset($want[$oid])) {
                    // Invariant: never apply day/legacy fallback to an existing row.
                    $pc = self::resolveNazopPriceCol(
                        $dayOpPrices,
                        $oid,
                        $existing,
                        $dayDefaultPc,
                        (int)($statusDefaults[$oid] ?? 0)
                    );
                    if ($existing) {
                        $oldPc = (int)$existing['price_col'];
                        $oldMm = (int)$existing['mas_max'];
                        if ($oldPc === $pc && $oldMm === $mm) {
                            continue;
                        }
                        if ($oldPc !== $pc) {
                            $logBits[] = self::buildLogLine('price', [
                                'id_operator' => $oid,
                                'dt' => $dayStart,
                                'from' => $oldPc,
                                'to' => $pc,
                            ]);
                        } elseif ($oldMm !== $mm) {
                            $logBits[] = self::buildLogLine('update', [
                                'id_operator' => $oid,
                                'dt' => $dayStart,
                                'price_col' => $pc,
                                'mas_max' => $mm,
                                'id_table' => (int)($existing['id_table'] ?? 0),
                            ]);
                        }
                        // Keep existing table (incl. 0); nazop must not invent о1.
                        self::update((int)$existing['id'], $pc, $mm, (int)($existing['id_table'] ?? 0));
                    } else {
                        // New shift: no table until nazcab assigns one (today only).
                        self::assign($dayStart, $oid, $pc, $mm, 0);
                        $logBits[] = self::buildLogLine('add', [
                            'id_operator' => $oid,
                            'dt' => $dayStart,
                            'price_col' => $pc,
                        ]);
                    }
                } elseif ($existing) {
                    if (class_exists('BranchContext', false) && BranchContext::isActive()) {
                        $curBranch = BranchContext::currentBranchId();
                        $exBranch = (int)($existing['id_branch'] ?? 0);
                        if ($curBranch > 0 && $exBranch > 0 && $exBranch !== $curBranch) {
                            continue;
                        }
                        if ($exBranch > 0 && !BranchContext::canAccessBranch($exBranch)) {
                            continue;
                        }
                    }
                    self::delete((int)$existing['id']);
                    $logBits[] = self::buildLogLine('remove', [
                        'id_operator' => $oid,
                        'dt' => $dayStart,
                    ]);
                }
            }
        }
        if ($logBits !== []) {
            self::logChangeHtml(implode('<br>', $logBits));
        }
        return t('workweeks.msg.saved');
    }

    /**
     * Oper nazcab matrix: days × already-scheduled staff with ID_TABLE (+ soft badges).
     *
     * @return array{
     *   days:list<array{ts:int,date:string,label:string,weekday:string,is_weekend:bool}>,
     *   operators:array<int,array{id:int,label:string,acronym:string,bg:string,fg:string,group:int,assist:bool,audio:bool}>,
     *   assigned:array<string,array<int,int>>,
     *   badges:array<string,array<int,string>>,
     *   table_names:array<int,string>,
     *   badge_options:array<string,string>,
     *   show_badges:bool,
     *   show_tables:bool
     * }
     */
    public static function nazcabMatrix(int $startTs, int $dayCount): array
    {
        $dayCount = max(1, min(120, $dayCount));
        $startTs = (int)strtotime(date('Y-m-d 00:00:00', $startTs));
        $endTs = $startTs + ($dayCount * 86400);

        $showTables = self::tablesActive();
        $tableNames = $showTables ? TablesRepository::names(true) : [];

        $showBadges = class_exists('BadgeAssignmentsRepository', false)
            && ModuleManager::isEnabled('audio')
            && Database::tableExists('base_badge_assignments');
        $badgeOptions = [];
        $badges = [];
        if ($showBadges) {
            $badgeOptions = ['0' => t('workweeks.nazcab.badge_none')];
            foreach (BadgeAssignmentsRepository::selectableCodes($startTs) as $code) {
                $badgeOptions[$code] = $code;
            }
            $badges = BadgeAssignmentsRepository::mapForDayRange($startTs, $endTs);
        }

        $assigned = [];
        /** @var array<int,array<string,mixed>> $opSeed first shift row per operator (has name/colors/group) */
        $opSeed = [];
        $activeBranch = (class_exists('BranchContext', false) && BranchContext::isActive())
            ? BranchContext::currentBranchId()
            : 0;
        $byDay = self::listForDayRange($startTs, $endTs, $activeBranch > 0 ? $activeBranch : null);
        foreach ($byDay as $dt => $rows) {
            $d = date('Y-m-d', (int)$dt);
            foreach ($rows as $row) {
                if (class_exists('BranchContext', false) && BranchContext::isActive()) {
                    $rb = (int)($row['id_branch'] ?? 0);
                    if ($rb > 0 && !BranchContext::canAccessBranch($rb)) {
                        continue;
                    }
                }
                $oid = (int)$row['id_operator'];
                if ($oid < 1 || !self::canNazcabOperator($oid)) {
                    continue;
                }
                // Hidden equipment staff: no table assignment, omit from nazcab columns.
                if ((int)($row['is_hidden'] ?? 0) > 0 || (int)($row['group'] ?? 0) === 4) {
                    continue;
                }
                $assigned[$d][$oid] = (int)($row['id_table'] ?? 0);
                if (!isset($opSeed[$oid])) {
                    $opSeed[$oid] = $row;
                }
            }
        }

        $audioOn = [];
        if ($showBadges && $opSeed !== []
            && Database::tableExists('base_users')
            && Database::columnExists('base_users', 'AUDIO_ANALYTICS_ENABLED')
        ) {
            $ids = array_keys($opSeed);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = Database::pdo()->prepare(
                "SELECT id, AUDIO_ANALYTICS_ENABLED AS audio FROM base_users WHERE id IN ($ph)"
            );
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) {
                $audioOn[(int)$u['id']] = !empty($u['audio']);
            }
        }

        $operators = [];
        foreach ($opSeed as $oid => $row) {
            $name = trim((string)($row['operator_name'] ?? ''));
            if ($name === '') {
                $name = '#' . $oid;
            }
            $bg = trim((string)($row['color'] ?? ''));
            $fg = trim((string)($row['color_text'] ?? ''));
            $group = (int)($row['group'] ?? 0);
            $operators[$oid] = [
                'id' => $oid,
                'label' => $name,
                'acronym' => class_exists('CalendarTimeline', false)
                    ? CalendarTimeline::acronym($name)
                    : mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8'),
                'bg' => $bg !== '' ? $bg : 'var(--bg-input)',
                'fg' => $fg !== '' ? $fg : 'var(--text)',
                'group' => $group,
                'assist' => $group === 3,
                'audio' => !empty($audioOn[$oid]),
            ];
        }
        uasort(
            $operators,
            static function (array $a, array $b): int {
                $ga = (int)($a['group'] ?? 0);
                $gb = (int)($b['group'] ?? 0);
                if ($ga !== $gb) {
                    return $ga <=> $gb;
                }
                return strcasecmp((string)$a['label'], (string)$b['label']);
            }
        );

        $days = [];
        for ($i = 0; $i < $dayCount; $i++) {
            $ts = $startTs + ($i * 86400);
            $n = (int)date('N', $ts);
            $days[] = [
                'ts' => $ts,
                'date' => date('Y-m-d', $ts),
                'label' => date('d.m.Y', $ts),
                'weekday' => class_exists('CalendarWeek', false)
                    ? CalendarWeek::weekdayShort($n)
                    : date('D', $ts),
                'is_weekend' => $n >= 6,
            ];
        }

        return [
            'days' => $days,
            'operators' => $operators,
            'assigned' => $assigned,
            'badges' => $badges,
            'table_names' => $tableNames,
            'badge_options' => $badgeOptions,
            'show_badges' => $showBadges,
            'show_tables' => $showTables,
        ];
    }

    /**
     * Save nazcab: UPDATE ID_TABLE on existing shifts; soft badge day assigns.
     *
     * @param array<string,array<int|string,int|string>> $tables date => opId => id_table
     * @param array<string,array<int|string,string>> $badges date => opId => badge code
     */
    public static function saveNazcabMatrix(array $tables, array $badges = []): string
    {
        if (!self::canNazcab()) {
            throw new RuntimeException(t('workweeks.err.no_assign'));
        }
        $tablesOn = self::tablesActive();
        $canBadges = self::nazcabBadgesAvailable();
        if (!$tablesOn && !$canBadges) {
            throw new RuntimeException(t('workweeks.nazcab.err.tables_off'));
        }

        $today = date('Y-m-d');
        $todayStart = (int)(strtotime($today . ' 00:00:00') ?: time());
        $periodOk = self::canNazcabPeriod();
        if (!$periodOk && $badges !== []) {
            // Ordinary admins: badges for today only (ignore crafted multi-day POST).
            $badges = isset($badges[$today]) && is_array($badges[$today])
                ? [$today => $badges[$today]]
                : [];
        }

        $dateSet = [$today => true];
        foreach (array_keys($badges) as $d) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d)) {
                $dateSet[(string)$d] = true;
            }
        }
        $sorted = array_keys($dateSet);
        sort($sorted);
        $rangeStart = strtotime($sorted[0] . ' 00:00:00');
        $rangeEnd = strtotime($sorted[count($sorted) - 1] . ' 00:00:00');
        if ($rangeStart === false || $rangeEnd === false) {
            return t('workweeks.msg.saved');
        }
        $rangeStart = (int)$rangeStart;
        $rangeEnd = (int)$rangeEnd + 86400;
        $byDay = self::listForDayRange($rangeStart, $rangeEnd);
        /** @var array<string,array<int,array<string,mixed>>> $existingByDate */
        $existingByDate = [];
        foreach ($byDay as $dt => $rows) {
            $d = date('Y-m-d', (int)$dt);
            foreach ($rows as $row) {
                if ((int)($row['is_hidden'] ?? 0) > 0 || (int)($row['group'] ?? 0) === 4) {
                    continue;
                }
                $existingByDate[$d][(int)$row['id_operator']] = $row;
            }
        }

        $updatedTables = 0;
        $logBits = [];
        $logTables = self::shouldLogTableChange();
        if ($tablesOn) {
            $validTableIds = [];
            foreach (array_keys(TablesRepository::names(true)) as $tid) {
                $validTableIds[(int)$tid] = true;
            }
            // Sections: today only — ignore any other dates from a crafted POST.
            $todayTables = is_array($tables[$today] ?? null) ? $tables[$today] : [];
            $todayMap = $existingByDate[$today] ?? [];
            foreach ($todayTables as $oid => $tidRaw) {
                $oid = (int)$oid;
                if ($oid < 1 || !self::canNazcabOperator($oid) || !isset($todayMap[$oid])) {
                    continue;
                }
                $existing = $todayMap[$oid];
                if ((int)($existing['assist_team'] ?? 0) > 0 || (int)($existing['group'] ?? 0) === 3) {
                    continue;
                }
                // 0 = unassigned (К+С). Do NOT normalizeTableId(0)→1.
                $tid = max(0, (int)$tidRaw);
                if ($tid > 0 && !isset($validTableIds[$tid])) {
                    continue;
                }
                $prevTid = (int)$existing['id_table'];
                if ($prevTid === $tid) {
                    continue;
                }
                self::updateTableId((int)$existing['id'], $tid);
                $updatedTables++;
                if ($logTables) {
                    $logBits[] = self::buildLogLine('table', [
                        'id_operator' => $oid,
                        'dt' => $todayStart,
                        'from_table' => $prevTid,
                        'to_table' => $tid,
                    ]);
                }
            }
        }

        $updatedBadges = 0;
        if ($canBadges && $badges !== []) {
            $audioOps = [];
            $needAudio = [];
            foreach ($badges as $byOp) {
                if (!is_array($byOp)) {
                    continue;
                }
                foreach (array_keys($byOp) as $oid) {
                    $oid = (int)$oid;
                    if ($oid > 0) {
                        $needAudio[$oid] = true;
                    }
                }
            }
            if ($needAudio !== []
                && Database::tableExists('base_users')
                && Database::columnExists('base_users', 'AUDIO_ANALYTICS_ENABLED')
            ) {
                $ids = array_keys($needAudio);
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $st = Database::pdo()->prepare(
                    "SELECT id FROM base_users WHERE id IN ($ph) AND AUDIO_ANALYTICS_ENABLED > 0"
                );
                $st->execute($ids);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                    $audioOps[(int)$id] = true;
                }
            }
            $currentBadges = BadgeAssignmentsRepository::mapForDayRange($rangeStart, $rangeEnd);
            foreach ($badges as $date => $byOp) {
                $date = (string)$date;
                if (!isset($existingByDate[$date]) || !is_array($byOp)) {
                    continue;
                }
                $dayStart = (int)strtotime($date . ' 00:00:00');
                foreach ($byOp as $oid => $badge) {
                    $oid = (int)$oid;
                    if ($oid < 1 || !self::canNazcabOperator($oid) || !isset($existingByDate[$date][$oid])) {
                        continue;
                    }
                    if (empty($audioOps[$oid])) {
                        continue;
                    }
                    $badge = trim((string)$badge);
                    if ($badge === 'not_on_shift') {
                        $badge = '0';
                    }
                    $prev = trim((string)($currentBadges[$date][$oid] ?? '0'));
                    if ($prev === $badge || ($prev === '' && ($badge === '' || $badge === '0'))) {
                        continue;
                    }
                    if (BadgeAssignmentsRepository::saveForDay($oid, $dayStart, $badge)) {
                        $updatedBadges++;
                    }
                }
            }
        }

        if ($logBits !== []) {
            self::logChangeHtml(implode('<br>', $logBits), 'workweeks.log.header_table');
        }
        if ($updatedTables < 1 && $updatedBadges < 1) {
            return t('workweeks.msg.saved');
        }
        return t('workweeks.nazcab.msg.saved', [
            'tables' => (string)$updatedTables,
            'badges' => (string)$updatedBadges,
        ]);
    }

    /**
     * Set ID_TABLE without normalizeTableId(0)→1 (nazcab allows unassigned = 0).
     */
    public static function updateTableId(int $id, int $idTable): void
    {
        if ($id < 1 || !Database::tableExists('base_workweeks')) {
            return;
        }
        $idTable = max(0, $idTable);
        Database::pdo()->prepare(
            'UPDATE base_workweeks SET ID_TABLE = ? WHERE ID = ?'
        )->execute([$idTable, $id]);
        self::clearShiftsCache();
    }

    /**
     * Clear massage-table assignments from $fromDayStart inclusive (local ops cleanup).
     *
     * @return int rows updated
     */
    public static function clearTableAssignmentsFrom(int $fromDayStart): int
    {
        if ($fromDayStart < 1 || !Database::tableExists('base_workweeks')) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_workweeks SET ID_TABLE = 0 WHERE DT >= ? AND ID_TABLE <> 0'
        );
        $st->execute([$fromDayStart]);
        self::clearShiftsCache();
        return $st->rowCount();
    }

    /**
     * Future days with open masseur slots (oper needed_people_future_dates).
     * slots = first MAS_MAX of the day − count of masseurs/part-timers (status 1|18, not assist/hidden/admin).
     *
     * @return list<array{dt:int,date_formatted:string,day_key:string}>
     */
    public static function neededPeopleFutureDates(?int $fromTs = null, int $limitDays = 90): array
    {
        if (!Database::tableExists('base_workweeks') || !Database::tableExists('base_users')) {
            return [];
        }
        $fromTs = $fromTs ?? (int)mktime(0, 0, 0, (int)date('n'), (int)date('j'), (int)date('Y'));
        $limitDays = max(1, min(120, $limitDays));
        $periodEnd = $fromTs + $limitDays * 86400;

        $pdo = Database::pdo();
        $ops = [];
        $stOps = $pdo->query(
            "SELECT id, ID_STATUS, ASSIST_TEAM, IS_HIDDEN FROM base_users WHERE enabled = '1'"
        );
        if ($stOps) {
            foreach ($stOps->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $ops[(int)$row['id']] = $row;
            }
        }

        $st = $pdo->prepare(
            'SELECT DT AS dt, ID_OPERATOR AS id_operator, MAS_MAX AS mas_max
             FROM base_workweeks
             WHERE DT >= ? AND DT < ?
             ORDER BY DT ASC, ID ASC'
        );
        $st->execute([$fromTs, $periodEnd]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return [];
        }

        $result = [];
        $oldDt = 0;
        $slots = 0;
        $first = true;
        foreach ($rows as $row) {
            $dt = (int)$row['dt'];
            $idop = (int)$row['id_operator'];
            if ($oldDt !== $dt) {
                if (!$first && $slots > 0) {
                    $result[] = self::neededPeopleDateRow($oldDt);
                }
                $oldDt = $dt;
                $slots = max(0, (int)$row['mas_max']);
                $first = false;
            }
            $op = $ops[$idop] ?? null;
            if ($op === null) {
                continue;
            }
            if (!empty($op['ASSIST_TEAM']) || !empty($op['IS_HIDDEN'])) {
                continue;
            }
            $status = (int)($op['ID_STATUS'] ?? 0);
            if ($status === 2) {
                continue;
            }
            if ($status === 1 || $status === 18) {
                $slots--;
            }
        }
        if (!$first && $slots > 0) {
            $result[] = self::neededPeopleDateRow($oldDt);
        }
        return $result;
    }

    /**
     * @return array{dt:int,date_formatted:string,day_key:string}
     */
    private static function neededPeopleDateRow(int $dt): array
    {
        $w = (int)date('w', $dt);
        $keys = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
        return [
            'dt' => $dt,
            'date_formatted' => date('d.m.Y', $dt),
            'day_key' => $keys[$w] ?? 'sun',
        ];
    }

    /** Masseur / part-time (oper name_enabled 1|18), not assist/hidden. */
    public static function isMasseurOrParttime(int $userId): bool
    {
        if ($userId < 1) {
            return false;
        }
        $u = UsersRepository::find($userId);
        if ($u === null || (string)($u['enabled'] ?? '') !== '1') {
            return false;
        }
        if (!empty($u['ASSIST_TEAM']) || !empty($u['IS_HIDDEN'])) {
            return false;
        }
        $status = (int)($u['ID_STATUS'] ?? $u['status_id'] ?? 0);
        return $status === 1 || $status === 18;
    }

    public static function onShiftToday(int $userId, ?int $now = null): bool
    {
        if ($userId < 1) {
            return false;
        }
        $now = $now ?? time();
        $dayStart = (int)mktime(0, 0, 0, (int)date('n', $now), (int)date('j', $now), (int)date('Y', $now));
        return self::findByDayOperator($dayStart, $userId) !== null;
    }
}
