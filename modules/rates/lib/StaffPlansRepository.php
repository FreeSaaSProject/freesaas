<?php
declare(strict_types=1);

/**
 * Specialist month plan, ₽/hour norm, bonus tiers.
 * Independent of acquisition.
 */
final class StaffPlansRepository
{
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_BUDGET = 'budget';

    public static function tableReady(): bool
    {
        return Database::tableExists('base_staff_plans');
    }

    /** SOURCE column arrives with migration 007; older schemas behave as «manual». */
    public static function hasSourceColumn(): bool
    {
        return Database::columnExists('base_staff_plans', 'SOURCE');
    }

    /** SELECT fragment (leading comma) for the plan source. */
    private static function sourceSelect(): string
    {
        return self::hasSourceColumn() ? ', SOURCE AS source' : ", 'manual' AS source";
    }

    /** Plan sum is owned by the budget income plan: read-only in rates while budget is enabled. */
    public static function isBudgetLocked(?array $row): bool
    {
        return $row !== null
            && (string)($row['source'] ?? self::SOURCE_MANUAL) === self::SOURCE_BUDGET
            && ModuleManager::isEnabled('budget');
    }

    /**
     * @param array{operator_id?:int,period_ym?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['ID > 0'];
        $params = [];
        $op = (int)($opts['operator_id'] ?? 0);
        if ($op > 0) {
            $where[] = 'ID_OPERATOR = ?';
            $params[] = $op;
        }
        $ym = trim((string)($opts['period_ym'] ?? ''));
        if ($ym !== '' && preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $where[] = 'PERIOD_YM = ?';
            $params[] = $ym;
        }
        $sqlWhere = implode(' AND ', $where);
        $limit = max(1, min(200, (int)($opts['limit'] ?? 50)));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $pdo = Database::pdo();
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_staff_plans WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();
        $st = $pdo->prepare(
            "SELECT ID AS id, ID_OPERATOR AS operator_id, PERIOD_YM AS period_ym,
                    PLAN_SUM AS plan_sum, NORM_RUB_HOUR AS norm_rub_hour,
                    BONUS_TIERS AS bonus_tiers, NOTE AS note, DT_UPDATE AS dt_update" . self::sourceSelect() . "
             FROM base_staff_plans WHERE $sqlWhere
             ORDER BY PERIOD_YM DESC, ID_OPERATOR ASC
             LIMIT $limit OFFSET $offset"
        );
        $st->execute($params);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = self::cast($row);
        }
        return ['items' => $items, 'total' => $total];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_OPERATOR AS operator_id, PERIOD_YM AS period_ym,
                    PLAN_SUM AS plan_sum, NORM_RUB_HOUR AS norm_rub_hour,
                    BONUS_TIERS AS bonus_tiers, NOTE AS note, DT_UPDATE AS dt_update' . self::sourceSelect() . '
             FROM base_staff_plans WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::cast($row) : null;
    }

    public static function findByOperatorPeriod(int $operatorId, string $periodYm): ?array
    {
        if ($operatorId < 1 || !preg_match('/^\d{4}-\d{2}$/', $periodYm) || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_OPERATOR AS operator_id, PERIOD_YM AS period_ym,
                    PLAN_SUM AS plan_sum, NORM_RUB_HOUR AS norm_rub_hour,
                    BONUS_TIERS AS bonus_tiers, NOTE AS note, DT_UPDATE AS dt_update' . self::sourceSelect() . '
             FROM base_staff_plans WHERE ID_OPERATOR = ? AND PERIOD_YM = ? LIMIT 1'
        );
        $st->execute([$operatorId, $periodYm]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::cast($row) : null;
    }

    /** @param array<string,mixed> $post */
    public static function save(?int $id, array $post): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException(t('rates.plans.err.no_table'));
        }
        $operatorId = max(0, (int)($post['operator_id'] ?? 0));
        $periodYm = trim((string)($post['period_ym'] ?? ''));
        if ($operatorId < 1) {
            throw new InvalidArgumentException(t('rates.plans.err.operator'));
        }
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            throw new InvalidArgumentException(t('rates.plans.err.period'));
        }
        $planSum = (float)($post['plan_sum'] ?? 0);
        $norm = (float)($post['norm_rub_hour'] ?? 0);
        $tiers = self::normalizeTiers($post['bonus_tiers'] ?? '');
        $note = trim((string)($post['note'] ?? ''));
        $pdo = Database::pdo();
        if ($id !== null && $id > 0) {
            $current = self::find($id);
            $hasSource = self::hasSourceColumn();
            $keepBudget = $current !== null
                && self::isBudgetLocked($current)
                && (int)$current['operator_id'] === $operatorId
                && (string)$current['period_ym'] === $periodYm;
            if ($keepBudget) {
                // Budget-owned sum: posted plan_sum is ignored, SOURCE stays 'budget'.
                $planSum = (float)$current['plan_sum'];
            }
            $sql = 'UPDATE base_staff_plans SET ID_OPERATOR=?, PERIOD_YM=?, PLAN_SUM=?, NORM_RUB_HOUR=?,
                 BONUS_TIERS=?, NOTE=?, DT_UPDATE=?';
            $args = [$operatorId, $periodYm, $planSum, $norm, $tiers, $note, time()];
            if ($hasSource && !$keepBudget) {
                $sql .= ', SOURCE=?';
                $args[] = self::SOURCE_MANUAL;
            }
            $args[] = $id;
            $pdo->prepare($sql . ' WHERE ID=?')->execute($args);
            return $id;
        }
        $existing = self::findByOperatorPeriod($operatorId, $periodYm);
        if ($existing !== null) {
            return self::save((int)$existing['id'], $post);
        }
        $cols = 'ID_OPERATOR, PERIOD_YM, PLAN_SUM, NORM_RUB_HOUR, BONUS_TIERS, NOTE, DT_UPDATE';
        $marks = '?,?,?,?,?,?,?';
        $args = [$operatorId, $periodYm, $planSum, $norm, $tiers, $note, time()];
        if (self::hasSourceColumn()) {
            $cols .= ', SOURCE';
            $marks .= ',?';
            $args[] = self::SOURCE_MANUAL;
        }
        $pdo->prepare("INSERT INTO base_staff_plans ($cols) VALUES ($marks)")->execute($args);
        return (int)$pdo->lastInsertId();
    }

    /**
     * Apply month plan sums computed by `budget` (event `budget.income.saved`, `by_staff_all`).
     * Upserts (ID_OPERATOR, PERIOD_YM): PLAN_SUM + SOURCE='budget'; norm/tiers/note untouched.
     * Staff absent from the payload whose row is SOURCE='budget' get PLAN_SUM=0 (manual sums stay).
     *
     * @param array<int|string,mixed> $byStaffAll user_id => amount
     * @return array{applied:int,zeroed:int,skipped:string}
     */
    public static function applyBudget(string $ym, array $byStaffAll): array
    {
        $out = ['applied' => 0, 'zeroed' => 0, 'skipped' => ''];
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $out['skipped'] = 'period';
            return $out;
        }
        if (!self::tableReady() || !self::hasSourceColumn()) {
            $out['skipped'] = 'schema';
            return $out;
        }
        $amounts = [];
        foreach ($byStaffAll as $uid => $amount) {
            $uid = (int)$uid;
            if ($uid < 1 || !is_numeric($amount)) {
                continue;
            }
            $amounts[$uid] = (float)$amount;
        }
        $pdo = Database::pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $now = time();
            $up = $pdo->prepare(
                'INSERT INTO base_staff_plans (ID_OPERATOR, PERIOD_YM, PLAN_SUM, NORM_RUB_HOUR, BONUS_TIERS, NOTE, DT_UPDATE, SOURCE)
                 VALUES (?,?,?,0,?,?,?,?)
                 ON DUPLICATE KEY UPDATE PLAN_SUM = VALUES(PLAN_SUM), SOURCE = VALUES(SOURCE), DT_UPDATE = VALUES(DT_UPDATE)'
            );
            foreach ($amounts as $uid => $amount) {
                $up->execute([$uid, $ym, $amount, '[]', '', $now, self::SOURCE_BUDGET]);
                $out['applied']++;
            }
            $sql = 'UPDATE base_staff_plans SET PLAN_SUM = 0, DT_UPDATE = ?
                    WHERE PERIOD_YM = ? AND SOURCE = ? AND PLAN_SUM <> 0';
            $args = [$now, $ym, self::SOURCE_BUDGET];
            if ($amounts !== []) {
                $sql .= ' AND ID_OPERATOR NOT IN (' . implode(',', array_fill(0, count($amounts), '?')) . ')';
                array_push($args, ...array_keys($amounts));
            }
            $z = $pdo->prepare($sql);
            $z->execute($args);
            $out['zeroed'] = $z->rowCount();
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $out;
    }

    public static function delete(int $id): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_staff_plans WHERE ID = ?')->execute([$id]);
    }

    /** @param mixed $raw */
    private static function normalizeTiers($raw): string
    {
        if (is_array($raw)) {
            $out = [];
            foreach ($raw as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $from = (float)($t['from'] ?? $t['min'] ?? 0);
                $pct = (float)($t['pct'] ?? $t['bonus_pct'] ?? 0);
                $out[] = ['from' => $from, 'pct' => $pct];
            }
            return json_encode($out, JSON_UNESCAPED_UNICODE) ?: '[]';
        }
        $s = trim((string)$raw);
        if ($s === '') {
            return '[]';
        }
        $decoded = json_decode($s, true);
        if (!is_array($decoded)) {
            // Lines: "100000:5" = from plan% or absolute → bonus %
            $out = [];
            foreach (preg_split('/\r\n|\n|\r/', $s) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || strpos($line, ':') === false) {
                    continue;
                }
                [$a, $b] = array_map('trim', explode(':', $line, 2));
                $out[] = ['from' => (float)$a, 'pct' => (float)$b];
            }
            return json_encode($out, JSON_UNESCAPED_UNICODE) ?: '[]';
        }
        return self::normalizeTiers($decoded);
    }

    /** @param array<string,mixed> $row */
    private static function cast(array $row): array
    {
        $row['id'] = (int)($row['id'] ?? 0);
        $row['operator_id'] = (int)($row['operator_id'] ?? 0);
        $row['period_ym'] = (string)($row['period_ym'] ?? '');
        $row['plan_sum'] = (float)($row['plan_sum'] ?? 0);
        $row['norm_rub_hour'] = (float)($row['norm_rub_hour'] ?? 0);
        $row['note'] = (string)($row['note'] ?? '');
        $row['dt_update'] = (int)($row['dt_update'] ?? 0);
        $src = (string)($row['source'] ?? self::SOURCE_MANUAL);
        $row['source'] = $src === self::SOURCE_BUDGET ? self::SOURCE_BUDGET : self::SOURCE_MANUAL;
        $tiersRaw = (string)($row['bonus_tiers'] ?? '[]');
        $decoded = json_decode($tiersRaw, true);
        $row['bonus_tiers'] = is_array($decoded) ? $decoded : [];
        $row['bonus_tiers_raw'] = $tiersRaw;
        return $row;
    }
}
