<?php
declare(strict_types=1);

final class CrmActivitiesRepository
{
    public const KINDS = ['call', 'meeting', 'reminder', 'task'];

    public static function tableReady(): bool
    {
        return Database::tableExists('base_crm_activities');
    }

    /** @return list<array<string,mixed>> */
    public static function forDeal(int $dealId, bool $openOnly = false): array
    {
        if ($dealId < 1 || !self::tableReady()) {
            return [];
        }
        $sql = 'SELECT * FROM base_crm_activities WHERE deal_id = ?';
        if ($openOnly) {
            $sql .= ' AND done_at = 0';
        }
        $sql .= ' ORDER BY done_at ASC, due_at ASC, id ASC';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$dealId]);

        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array{kind?:string,title?:string,due_at?:int,responsible_user_id?:int} $data
     */
    public static function create(int $dealId, array $data): int
    {
        if ($dealId < 1 || !self::tableReady()) {
            throw new InvalidArgumentException(t('crm.err.activity_deal'));
        }
        $kind = strtolower(trim((string)($data['kind'] ?? 'reminder')));
        if (!in_array($kind, self::KINDS, true)) {
            $kind = 'reminder';
        }
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') {
            $title = t('crm.activity.kind.' . $kind);
        }
        $due = (int)($data['due_at'] ?? 0);
        if ($due < 1) {
            throw new InvalidArgumentException(t('crm.err.activity_due'));
        }
        $now = time();
        Database::pdo()->prepare(
            'INSERT INTO base_crm_activities
             (deal_id, kind, title, due_at, responsible_user_id, done_at, created_by, created_at, updated_at)
             VALUES (?,?,?,?,?,0,?,?,?)'
        )->execute([
            $dealId,
            $kind,
            $title,
            $due,
            (int)($data['responsible_user_id'] ?? 0),
            (int)Auth::userId(),
            $now,
            $now,
        ]);

        return (int)Database::pdo()->lastInsertId();
    }

    public static function complete(int $id): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_crm_activities SET done_at = ?, updated_at = ? WHERE id = ? AND done_at = 0'
        )->execute([time(), time(), $id]);
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_crm_activities WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Cross-deal activity list.
     *
     * @param array{responsible_user_id?:int,status?:string,when?:string,kind?:string,limit?:int,offset?:int,order?:string} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::tableReady() || !CrmDealsRepository::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        $status = trim((string)($opts['status'] ?? 'open'));
        if ($status === 'open') {
            $where[] = 'a.done_at = 0';
        } elseif ($status === 'done') {
            $where[] = 'a.done_at > 0';
        }
        $respId = (int)($opts['responsible_user_id'] ?? 0);
        if ($respId > 0) {
            $where[] = 'a.responsible_user_id = ?';
            $params[] = $respId;
        }
        $kind = strtolower(trim((string)($opts['kind'] ?? '')));
        if ($kind !== '' && in_array($kind, self::KINDS, true)) {
            $where[] = 'a.kind = ?';
            $params[] = $kind;
        }
        $when = trim((string)($opts['when'] ?? ''));
        $start = (int)mktime(0, 0, 0);
        $end = $start + 86400;
        if ($when === 'overdue') {
            $where[] = 'a.done_at = 0 AND a.due_at > 0 AND a.due_at < ?';
            $params[] = $start;
        } elseif ($when === 'today') {
            $where[] = 'a.done_at = 0 AND a.due_at >= ? AND a.due_at < ?';
            $params[] = $start;
            $params[] = $end;
        } elseif ($when === 'upcoming') {
            $where[] = 'a.done_at = 0 AND a.due_at >= ?';
            $params[] = $end;
        }
        if (class_exists('BranchContext', false) && class_exists('BranchesSchema', false)
            && BranchesSchema::hasBranchColumn('base_crm_deals')) {
            $bf = BranchContext::sqlFilter('d.ID_BRANCH', null, true);
            if ($bf['sql'] !== '') {
                $where[] = $bf['sql'];
                foreach ($bf['params'] as $bp) {
                    $params[] = $bp;
                }
            }
        }
        $sqlWhere = implode(' AND ', $where);
        $from = 'base_crm_activities a INNER JOIN base_crm_deals d ON d.id = a.deal_id';
        $pdo = Database::pdo();
        $stc = $pdo->prepare("SELECT COUNT(*) FROM {$from} WHERE {$sqlWhere}");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();
        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = 'a.done_at ASC, a.due_at ASC, a.id ASC';
        }
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = "SELECT a.*, d.title AS deal_title, d.pipeline_id, d.company_id,
                       p.name AS pipeline_name, co.name AS company_name
                FROM {$from}
                LEFT JOIN base_crm_pipelines p ON p.id = d.pipeline_id
                LEFT JOIN base_crm_companies co ON co.id = d.company_id
                WHERE {$sqlWhere} ORDER BY {$order}";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return ['items' => $items, 'total' => $total];
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'due_at' => 'a.due_at',
            'title' => 'a.title',
            'kind' => 'a.kind',
            'deal_title' => 'd.title',
            'id' => 'a.id',
        ];
    }

    /**
     * Distinct activity responsible ids (branch-scoped via the deal). Ignores list filters.
     *
     * @return list<int>
     */
    public static function distinctResponsibleUserIds(): array
    {
        if (!self::tableReady() || !CrmDealsRepository::tableReady()) {
            return [];
        }
        $where = ['a.responsible_user_id > 0'];
        $params = [];
        if (class_exists('BranchContext', false) && class_exists('BranchesSchema', false)
            && BranchesSchema::hasBranchColumn('base_crm_deals')) {
            $bf = BranchContext::sqlFilter('d.ID_BRANCH', null, true);
            if ($bf['sql'] !== '') {
                $where[] = $bf['sql'];
                foreach ($bf['params'] as $bp) {
                    $params[] = $bp;
                }
            }
        }
        $sql = 'SELECT DISTINCT a.responsible_user_id
                FROM base_crm_activities a
                INNER JOIN base_crm_deals d ON d.id = a.deal_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY a.responsible_user_id ASC';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $out[] = $id;
            }
        }

        return $out;
    }

    public static function delete(int $id): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_crm_activities WHERE id = ?')->execute([$id]);
    }

    /**
     * Board counters for current filter scope (ignores desk_preset itself).
     *
     * @param array<string,mixed> $dealFilters same keys as CrmDealsRepository::list opts (without desk_preset)
     * @return array{overdue:int,today:int,no_act:int}
     */
    public static function deskCounters(array $dealFilters): array
    {
        $empty = ['overdue' => 0, 'today' => 0, 'no_act' => 0];
        if (!self::tableReady() || !CrmDealsRepository::tableReady()) {
            return $empty;
        }
        $start = (int)mktime(0, 0, 0);
        $end = $start + 86400;
        $deals = self::scopedDeals($dealFilters);
        if ($deals === []) {
            return $empty;
        }
        $dealIds = array_column($deals, 'id');
        $in = implode(',', array_map('intval', $dealIds));
        $pdo = Database::pdo();
        $overdue = (int)$pdo->query(
            "SELECT COUNT(DISTINCT deal_id) FROM base_crm_activities
             WHERE done_at = 0 AND due_at > 0 AND due_at < {$start} AND deal_id IN ({$in})"
        )->fetchColumn();
        $today = (int)$pdo->query(
            "SELECT COUNT(DISTINCT deal_id) FROM base_crm_activities
             WHERE done_at = 0 AND due_at >= {$start} AND due_at < {$end} AND deal_id IN ({$in})"
        )->fetchColumn();
        $withOpen = $pdo->query(
            "SELECT DISTINCT deal_id FROM base_crm_activities WHERE done_at = 0 AND deal_id IN ({$in})"
        )->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $withOpenMap = array_fill_keys(array_map('intval', $withOpen), true);
        $skipNoAct = array_fill_keys(CrmDesk::noActSkipStageIds(), true);
        $noAct = 0;
        foreach ($deals as $deal) {
            if (isset($skipNoAct[(int)$deal['stage_id']])) {
                continue;
            }
            if (!isset($withOpenMap[(int)$deal['id']])) {
                $noAct++;
            }
        }

        return ['overdue' => $overdue, 'today' => $today, 'no_act' => $noAct];
    }

    /**
     * @param list<int> $dealIds
     * @return array<int,array{open:int,overdue:int,next_due:int}>
     */
    public static function badgesForDeals(array $dealIds): array
    {
        $out = [];
        foreach ($dealIds as $id) {
            $out[(int)$id] = ['open' => 0, 'overdue' => 0, 'next_due' => 0];
        }
        if ($dealIds === [] || !self::tableReady()) {
            return $out;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $dealIds))));
        if ($ids === []) {
            return $out;
        }
        $in = implode(',', $ids);
        $start = (int)mktime(0, 0, 0);
        $st = Database::pdo()->query(
            "SELECT deal_id, due_at FROM base_crm_activities
             WHERE done_at = 0 AND deal_id IN ({$in}) ORDER BY due_at ASC"
        );
        if (!$st) {
            return $out;
        }
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $did = (int)$row['deal_id'];
            if (!isset($out[$did])) {
                continue;
            }
            $out[$did]['open']++;
            $due = (int)$row['due_at'];
            if ($due > 0 && $due < $start) {
                $out[$did]['overdue']++;
            }
            if ($out[$did]['next_due'] < 1 && $due > 0) {
                $out[$did]['next_due'] = $due;
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $dealFilters
     * @return list<array{id:int,stage_id:int}>
     */
    private static function scopedDeals(array $dealFilters): array
    {
        $res = CrmDealsRepository::list(array_merge($dealFilters, [
            'limit' => 5000,
            'offset' => 0,
            'order' => 'd.id ASC',
            'desk_preset' => '',
        ]));
        $out = [];
        foreach ($res['items'] as $d) {
            $out[] = [
                'id' => (int)$d['id'],
                'stage_id' => (int)($d['stage_id'] ?? 0),
            ];
        }

        return $out;
    }
}
