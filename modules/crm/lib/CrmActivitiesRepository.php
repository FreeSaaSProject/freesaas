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
        $dealIds = self::scopedDealIds($dealFilters);
        if ($dealIds === []) {
            return $empty;
        }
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
        $noAct = 0;
        foreach ($dealIds as $did) {
            if (!isset($withOpenMap[$did])) {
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

    /** @param array<string,mixed> $dealFilters @return list<int> */
    private static function scopedDealIds(array $dealFilters): array
    {
        $res = CrmDealsRepository::list(array_merge($dealFilters, [
            'limit' => 5000,
            'offset' => 0,
            'order' => 'd.id ASC',
            'desk_preset' => '',
        ]));
        $ids = [];
        foreach ($res['items'] as $d) {
            $ids[] = (int)$d['id'];
        }

        return $ids;
    }
}
