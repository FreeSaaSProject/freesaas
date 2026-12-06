<?php
declare(strict_types=1);

/** Manual P&L line overrides (RM-02). */
final class OpiuOverridesRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_opiu_overrides');
    }

    /**
     * @return list<array{id:int,branch_id:int,ym:string,line_key:string,type_id:int,summ:float,note:string,user_id:int}>
     */
    public static function listForYm(string $ym, int $branchId = 0): array
    {
        if (!self::tableReady() || !preg_match('/^\d{4}-\d{2}$/', $ym)) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID, ID_BRANCH, YM, LINE_KEY, ID_TYPE, SUMM, NOTE, ID_USER
             FROM base_opiu_overrides
             WHERE YM = ? AND (ID_BRANCH = ? OR ID_BRANCH = 0)
             ORDER BY ID ASC'
        );
        $st->execute([$ym, $branchId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[] = [
                'id' => (int)$r['ID'],
                'branch_id' => (int)$r['ID_BRANCH'],
                'ym' => (string)$r['YM'],
                'line_key' => (string)$r['LINE_KEY'],
                'type_id' => (int)$r['ID_TYPE'],
                'summ' => (float)$r['SUMM'],
                'note' => (string)$r['NOTE'],
                'user_id' => (int)$r['ID_USER'],
            ];
        }
        return $out;
    }

    /**
     * Overrides keyed by period index for a report grid.
     *
     * @param array<int,array{start:int,end:int,Y?:int,m?:int}> $periods
     * @return array<int, list<array{line_key:string,type_id:int,summ:float,note:string}>>
     */
    public static function byPeriodIndex(array $periods, int $branchId = 0): array
    {
        if (!self::tableReady() || $periods === []) {
            return [];
        }
        $out = [];
        foreach ($periods as $n => $p) {
            if ((int)$n < 1) {
                continue;
            }
            $y = (int)($p['Y'] ?? date('Y', (int)($p['start'] ?? 0)));
            $m = (int)($p['m'] ?? date('n', (int)($p['start'] ?? 0)));
            if ($m < 1) {
                continue;
            }
            $ym = sprintf('%04d-%02d', $y, $m);
            foreach (self::listForYm($ym, $branchId) as $row) {
                $out[(int)$n][] = [
                    'line_key' => $row['line_key'],
                    'type_id' => $row['type_id'],
                    'summ' => $row['summ'],
                    'note' => $row['note'],
                ];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException('base_opiu_overrides missing');
        }
        $ym = (string)($data['ym'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            throw new InvalidArgumentException(t('finance.opiu.err.ym'));
        }
        $st = Database::pdo()->prepare(
            'INSERT INTO base_opiu_overrides (ID_BRANCH, YM, LINE_KEY, ID_TYPE, SUMM, NOTE, ID_USER, DT_CREATE)
             VALUES (?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            (int)($data['branch_id'] ?? 0),
            $ym,
            mb_substr(trim((string)($data['line_key'] ?? 'manual')), 0, 64),
            (int)($data['type_id'] ?? 0),
            (float)($data['summ'] ?? 0),
            mb_substr(trim((string)($data['note'] ?? '')), 0, 500),
            Auth::userId() ?: 0,
            time(),
        ]);
        return (int)Database::pdo()->lastInsertId();
    }

    public static function delete(int $id): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_opiu_overrides WHERE ID = ?')->execute([$id]);
    }
}
