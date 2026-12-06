<?php
declare(strict_types=1);

final class ProcedureTypesRepository
{
    public const COGS_NORMS = 1;
    public const COGS_ACTUAL = 0;
    /** Purchase/material DPS tagged with ID_PROCEDURE_TYPE (interim / cash axis). */
    public const COGS_DPS = 2;

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        $map = [
            'id' => 'ID',
            'type' => 'TYPE',
            'subtype' => 'SUBTYPE',
            'bonus' => 'BONUS_PROCENT',
            'parallels' => 'PARALLELS',
        ];
        if (Database::columnExists('base_procedure_types', 'COGS_MODE')) {
            $map['cogs'] = 'COGS_MODE';
        }
        return $map;
    }

    private static function cogsModeSelectSql(): string
    {
        return Database::columnExists('base_procedure_types', 'COGS_MODE')
            ? ', COGS_MODE AS cogs_mode'
            : ', 1 AS cogs_mode';
    }

    /**
     * @param array{order?:string} $opts
     * @return list<array<string,mixed>>
     */
    public static function listAll(array $opts = []): array
    {
        if (!Database::tableExists('base_procedure_types')) {
            return [];
        }
        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = 'TYPE ASC';
        }
        $st = Database::pdo()->query(
            'SELECT ID AS id, TYPE AS type, SUBTYPE AS subtype, DESCR AS descr,
                    BONUS_PROCENT AS bonus_procent, MULTIWORK AS multiwork,
                    IS_MEDICAL AS is_medical,
                    PARALLELS AS parallels, BONUS_PROCENT_OUT AS bonus_procent_out,
                    SITE_AMO_SHOW AS site_amo_show, CONS_REQ_AMO AS cons_req_amo'
            . self::cogsModeSelectSql() . '
             FROM base_procedure_types
             ORDER BY ' . $order
        );
        $rows = $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        foreach ($rows as $i => $row) {
            $rows[$i]['cogs_mode'] = self::normalizeCogsMode($row['cogs_mode'] ?? self::COGS_NORMS);
        }
        return $rows;
    }

    /** @return array<int,string> */
    public static function names(): array
    {
        if (!Database::tableExists('base_procedure_types')) {
            return [];
        }
        $out = [];
        $rows = Database::pdo()->query(
            'SELECT ID, TYPE, DESCR FROM base_procedure_types ORDER BY TYPE ASC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            $label = trim((string)$r['TYPE']);
            $descr = trim((string)($r['DESCR'] ?? ''));
            if ($descr !== '') {
                $label .= ' — ' . $descr;
            }
            $out[(int)$r['ID']] = $label !== '' ? $label : ('#' . (int)$r['ID']);
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_procedure_types')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, TYPE AS type, SUBTYPE AS subtype, DESCR AS descr,
                    BONUS_PROCENT AS bonus_procent, MULTIWORK AS multiwork,
                    IS_MEDICAL AS is_medical,
                    PARALLELS AS parallels, BONUS_PROCENT_OUT AS bonus_procent_out,
                    SITE_AMO_SHOW AS site_amo_show, CONS_REQ_AMO AS cons_req_amo'
            . self::cogsModeSelectSql() . '
             FROM base_procedure_types WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['cogs_mode'] = self::normalizeCogsMode($row['cogs_mode'] ?? self::COGS_NORMS);
        return $row;
    }

    public static function normalizeCogsMode(mixed $raw): int
    {
        $v = (int)$raw;
        if ($v === self::COGS_ACTUAL) {
            return self::COGS_ACTUAL;
        }
        if ($v === self::COGS_DPS) {
            return self::COGS_DPS;
        }
        return self::COGS_NORMS;
    }

    public static function cogsModeLabel(int $mode): string
    {
        if ($mode === self::COGS_ACTUAL) {
            return t('procedures.type.cogs_mode.actual');
        }
        if ($mode === self::COGS_DPS) {
            return t('procedures.type.cogs_mode.dps');
        }
        return t('procedures.type.cogs_mode.norms');
    }

    /** Compact label for list columns. */
    public static function cogsModeShortLabel(int $mode): string
    {
        if ($mode === self::COGS_ACTUAL) {
            return t('procedures.type.cogs_mode.actual_short');
        }
        if ($mode === self::COGS_DPS) {
            return t('procedures.type.cogs_mode.dps_short');
        }
        return t('procedures.type.cogs_mode.norms_short');
    }

    /**
     * @return array<int,string> mode const => full label (for bulk select)
     */
    public static function cogsModeOptions(): array
    {
        return [
            self::COGS_NORMS => self::cogsModeLabel(self::COGS_NORMS),
            self::COGS_ACTUAL => self::cogsModeLabel(self::COGS_ACTUAL),
            self::COGS_DPS => self::cogsModeLabel(self::COGS_DPS),
        ];
    }

    /**
     * @param list<int> $ids
     * @return int updated count
     */
    public static function setCogsModeByIds(array $ids, int $mode): int
    {
        $mode = self::normalizeCogsMode($mode);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_procedure_types')
            || !Database::columnExists('base_procedure_types', 'COGS_MODE')
        ) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            "UPDATE base_procedure_types SET COGS_MODE = ? WHERE ID IN ($placeholders)"
        );
        $st->execute(array_merge([$mode], $ids));
        if (class_exists('ProcedureTypeCogs', false)) {
            ProcedureTypeCogs::resetCache();
        }
        return $st->rowCount();
    }

    /** Show COGS mode UI when any consumer module is on. */
    public static function showCogsModeField(): bool
    {
        foreach (['finance', 'abcd', 'norms', 'stickers'] as $mid) {
            if (class_exists('ModuleManager', false) && ModuleManager::isEnabled($mid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function dataFromPost(array $post): array
    {
        $type = trim((string)($post['type'] ?? ''));
        if ($type === '') {
            throw new InvalidArgumentException(t('procedures.type.err.name_required'));
        }
        $data = [
            'type' => mb_substr($type, 0, 255),
            'subtype' => max(0, (int)($post['subtype'] ?? 0)),
            'descr' => mb_substr(trim((string)($post['descr'] ?? '')), 0, 255),
            'bonus_procent' => (float)($post['bonus_procent'] ?? 0),
            'multiwork' => !empty($post['multiwork']) ? 1 : 0,
            'is_medical' => !empty($post['is_medical']) ? 1 : 0,
            'parallels' => max(0, (int)($post['parallels'] ?? 0)),
            'bonus_procent_out' => max(0.0, (float)($post['bonus_procent_out'] ?? 0)),
            'site_amo_show' => !empty($post['site_amo_show']) ? 1 : 0,
            'cons_req_amo' => max(0, (int)($post['cons_req_amo'] ?? 0)),
        ];
        if (Database::columnExists('base_procedure_types', 'COGS_MODE')) {
            $data['cogs_mode'] = self::normalizeCogsMode($post['cogs_mode'] ?? self::COGS_NORMS);
        }
        return $data;
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $hasCogs = Database::columnExists('base_procedure_types', 'COGS_MODE');
        if ($hasCogs) {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_procedure_types
                 (TYPE, SUBTYPE, DESCR, BONUS_PROCENT, MULTIWORK, IS_MEDICAL,
                  PARALLELS, BONUS_PROCENT_OUT, SITE_AMO_SHOW, CONS_REQ_AMO, COGS_MODE)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $data['type'],
                $data['subtype'],
                $data['descr'],
                $data['bonus_procent'],
                $data['multiwork'],
                $data['is_medical'],
                $data['parallels'],
                $data['bonus_procent_out'],
                $data['site_amo_show'],
                $data['cons_req_amo'],
                self::normalizeCogsMode($data['cogs_mode'] ?? self::COGS_NORMS),
            ]);
        } else {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_procedure_types
                 (TYPE, SUBTYPE, DESCR, BONUS_PROCENT, MULTIWORK, IS_MEDICAL,
                  PARALLELS, BONUS_PROCENT_OUT, SITE_AMO_SHOW, CONS_REQ_AMO)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $data['type'],
                $data['subtype'],
                $data['descr'],
                $data['bonus_procent'],
                $data['multiwork'],
                $data['is_medical'],
                $data['parallels'],
                $data['bonus_procent_out'],
                $data['site_amo_show'],
                $data['cons_req_amo'],
            ]);
        }
        return (int)Database::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid procedure type id');
        }
        $hasCogs = Database::columnExists('base_procedure_types', 'COGS_MODE');
        if ($hasCogs) {
            $st = Database::pdo()->prepare(
                'UPDATE base_procedure_types SET
                 TYPE = ?, SUBTYPE = ?, DESCR = ?, BONUS_PROCENT = ?, MULTIWORK = ?,
                 IS_MEDICAL = ?, PARALLELS = ?, BONUS_PROCENT_OUT = ?,
                 SITE_AMO_SHOW = ?, CONS_REQ_AMO = ?, COGS_MODE = ?
                 WHERE ID = ?'
            );
            $st->execute([
                $data['type'],
                $data['subtype'],
                $data['descr'],
                $data['bonus_procent'],
                $data['multiwork'],
                $data['is_medical'],
                $data['parallels'],
                $data['bonus_procent_out'],
                $data['site_amo_show'],
                $data['cons_req_amo'],
                self::normalizeCogsMode($data['cogs_mode'] ?? self::COGS_NORMS),
                $id,
            ]);
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_procedure_types SET
             TYPE = ?, SUBTYPE = ?, DESCR = ?, BONUS_PROCENT = ?, MULTIWORK = ?,
             IS_MEDICAL = ?, PARALLELS = ?, BONUS_PROCENT_OUT = ?,
             SITE_AMO_SHOW = ?, CONS_REQ_AMO = ?
             WHERE ID = ?'
        );
        $st->execute([
            $data['type'],
            $data['subtype'],
            $data['descr'],
            $data['bonus_procent'],
            $data['multiwork'],
            $data['is_medical'],
            $data['parallels'],
            $data['bonus_procent_out'],
            $data['site_amo_show'],
            $data['cons_req_amo'],
            $id,
        ]);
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
        if ($ids === [] || !Database::tableExists('base_procedure_types')) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare("DELETE FROM base_procedure_types WHERE ID IN ($placeholders)");
        $st->execute($ids);
        return $st->rowCount();
    }
}
