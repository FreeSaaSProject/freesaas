<?php
declare(strict_types=1);

/** Saved drafts of base_planner_models. */
final class PlannerStore
{
    public static function ready(): bool
    {
        return Database::tableExists('base_planner_models');
    }

    /** @return array<string,mixed>|null */
    public static function find(string $ym, int $branchId): ?array
    {
        if (!self::ready() || !preg_match('/^\d{4}-\d{2}$/', $ym)) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID, PERIOD_YM, ID_BRANCH, PROFILE, BASE_KIND, BASE_JSON, STATE_JSON, ID_USER, DT_CREATE, DT_UPDATE
             FROM base_planner_models WHERE PERIOD_YM = ? AND ID_BRANCH = ? LIMIT 1'
        );
        $st->execute([$ym, $branchId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $base = json_decode((string)($row['BASE_JSON'] ?? ''), true);
        $state = json_decode((string)($row['STATE_JSON'] ?? ''), true);
        return [
            'id' => (int)$row['ID'],
            'period_ym' => (string)$row['PERIOD_YM'],
            'branch_id' => (int)$row['ID_BRANCH'],
            'profile' => (string)$row['PROFILE'],
            'base_kind' => (string)$row['BASE_KIND'],
            'base' => is_array($base) ? $base : [],
            'state' => is_array($state) ? $state : [],
            'user_id' => (int)$row['ID_USER'],
            'dt_update' => (int)$row['DT_UPDATE'],
        ];
    }

    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $state
     */
    public static function save(string $ym, int $branchId, string $profile, string $baseKind, array $base, array $state, int $userId): void
    {
        if (!self::ready()) {
            throw new RuntimeException(t('planner.err.no_table'));
        }
        $now = time();
        $baseJson = json_encode($base, JSON_UNESCAPED_UNICODE);
        $stateJson = json_encode($state, JSON_UNESCAPED_UNICODE);
        $prev = self::find($ym, $branchId);
        if ($prev === null) {
            Database::pdo()->prepare(
                'INSERT INTO base_planner_models
                    (PERIOD_YM, ID_BRANCH, PROFILE, BASE_KIND, BASE_JSON, STATE_JSON, ID_USER, DT_CREATE, DT_UPDATE)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$ym, $branchId, $profile, $baseKind, $baseJson, $stateJson, $userId, $now, $now]);
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_planner_models
             SET PROFILE = ?, BASE_KIND = ?, BASE_JSON = ?, STATE_JSON = ?, ID_USER = ?, DT_UPDATE = ?
             WHERE PERIOD_YM = ? AND ID_BRANCH = ?'
        )->execute([$profile, $baseKind, $baseJson, $stateJson, $userId, $now, $ym, $branchId]);
    }
}
