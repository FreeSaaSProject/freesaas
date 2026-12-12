<?php
declare(strict_types=1);

/**
 * Chunked backfill + schema finalize for fullstats type normalization.
 * Invoked by LongJob terminals.fullstats_normalize; migration 008 reuses finalizeSchema.
 */
final class FullstatsNormalize
{
    public const PHASE_SCHEMA = 'schema';
    public const PHASE_SEED = 'seed';
    public const PHASE_BACKFILL = 'backfill';
    public const PHASE_DELETE_JUNK = 'delete_junk';
    public const PHASE_INDEXES = 'indexes';
    public const PHASE_FINALIZE = 'finalize';
    public const PHASE_DONE = 'done';

    public static function columnExists(string $table, string $col): bool
    {
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $st->execute([$table, $col]);
        return (bool)$st->fetchColumn();
    }

    public static function indexExists(string $table, string $name): bool
    {
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1'
        );
        $st->execute([$table, $name]);
        return (bool)$st->fetchColumn();
    }

    public static function hasLegacyTitleColumn(): bool
    {
        return self::columnExists('base_fullstats', 'TITLE_FULL');
    }

    public static function hasFkColumn(): bool
    {
        return self::columnExists('base_fullstats', 'ID_TICKET_TYPE');
    }

    /**
     * All visit-side normalize columns present (partial ALTER must not switch readers to JOIN SQL).
     */
    public static function visitColumnsReady(): bool
    {
        if (!Database::tableExists('base_fullstats')) {
            return false;
        }
        return self::hasFkColumn()
            && self::columnExists('base_fullstats', 'ONEC_PACKAGE_ID')
            && self::columnExists('base_fullstats', 'ONEC_DOC_DATE')
            && self::columnExists('base_fullstats', 'TITLE_NOTE');
    }

    /** Types catalog + visit columns — safe to run normalized SELECT/INSERT. */
    public static function canUseNormalizedQueries(): bool
    {
        return self::visitColumnsReady()
            && FullstatsTicketTypesRepository::tableExists();
    }

    /**
     * Ensure types table + visit columns exist (no indexes — those are PHASE_INDEXES after junk delete).
     * ADD COLUMN prefers ALGORITHM=INSTANT (MySQL 8) so a 1GB table is not rebuilt.
     *
     * @return array{ok:bool,message:string,added_cols:list<string>}
     */
    public static function ensureVisitColumns(): array
    {
        $pdo = Database::pdo();
        $addedCols = [];

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS base_fullstats_ticket_types (
                ID MEDIUMINT UNSIGNED NOT NULL AUTO_INCREMENT,
                TICKET_TYPE VARCHAR(255) NOT NULL DEFAULT '',
                TITLE_SAMPLE VARCHAR(255) NOT NULL DEFAULT '',
                ID_TYPE TINYINT UNSIGNED NOT NULL DEFAULT 0,
                IS_LIMITED TINYINT UNSIGNED NOT NULL DEFAULT 0,
                IS_PAYER TINYINT UNSIGNED NOT NULL DEFAULT 0,
                IS_OASIS TINYINT UNSIGNED NOT NULL DEFAULT 0,
                IS_ABONEMENT TINYINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (ID),
                UNIQUE KEY uq_ticket_type (TICKET_TYPE)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        if (!Database::tableExists('base_fullstats')) {
            return [
                'ok' => true,
                'message' => 'no base_fullstats',
                'added_cols' => [],
            ];
        }

        $addCol = static function (string $ddl, string $col) use ($pdo, &$addedCols): void {
            if (FullstatsNormalize::columnExists('base_fullstats', $col)) {
                return;
            }
            try {
                $pdo->exec('ALTER TABLE base_fullstats ' . $ddl . ', ALGORITHM=INSTANT');
            } catch (Throwable $e) {
                // Older MySQL / unsupported INSTANT — fall back (may lock longer).
                $pdo->exec('ALTER TABLE base_fullstats ' . $ddl);
            }
            $addedCols[] = $col;
        };

        // One column per call would be safer on weird hosts; four INSTANT adds are usually <1s.
        $addCol(
            'ADD COLUMN ID_TICKET_TYPE MEDIUMINT UNSIGNED NOT NULL DEFAULT 0',
            'ID_TICKET_TYPE'
        );
        $addCol(
            'ADD COLUMN ONEC_PACKAGE_ID INT UNSIGNED NOT NULL DEFAULT 0',
            'ONEC_PACKAGE_ID'
        );
        $addCol(
            'ADD COLUMN ONEC_DOC_DATE DATE NULL DEFAULT NULL',
            'ONEC_DOC_DATE'
        );
        $addCol(
            "ADD COLUMN TITLE_NOTE VARCHAR(40) NOT NULL DEFAULT ''",
            'TITLE_NOTE'
        );

        FullstatsRepository::clearDayCache();
        $ready = self::visitColumnsReady();
        return [
            'ok' => $ready,
            'message' => $ready
                ? 'schema ready'
                : 'visit columns incomplete',
            'added_cols' => $addedCols,
        ];
    }

    /**
     * Add at most one secondary index per call (after junk delete — smaller table).
     *
     * @return array{ok:bool,done:bool,added:?string,message:string}
     */
    public static function ensureVisitIndexesChunk(): array
    {
        if (!Database::tableExists('base_fullstats') || !self::visitColumnsReady()) {
            return ['ok' => false, 'done' => false, 'added' => null, 'message' => 'columns missing'];
        }
        $pending = [
            'idx_id_ticket_type' => 'KEY idx_id_ticket_type (ID_TICKET_TYPE)',
            'idx_onec_package_id' => 'KEY idx_onec_package_id (ONEC_PACKAGE_ID)',
        ];
        $pdo = Database::pdo();
        foreach ($pending as $name => $ddl) {
            if (self::indexExists('base_fullstats', $name)) {
                continue;
            }
            try {
                $pdo->exec(
                    'ALTER TABLE base_fullstats ADD ' . $ddl . ', ALGORITHM=INPLACE, LOCK=NONE'
                );
            } catch (Throwable $e) {
                $pdo->exec('ALTER TABLE base_fullstats ADD ' . $ddl);
            }
            return [
                'ok' => true,
                'done' => false,
                'added' => $name,
                'message' => 'added ' . $name,
            ];
        }
        return ['ok' => true, 'done' => true, 'added' => null, 'message' => 'indexes ready'];
    }

    /** True when legacy VARCHAR columns are gone. */
    public static function isNormalized(): bool
    {
        return Database::tableExists('base_fullstats')
            && self::visitColumnsReady()
            && !self::hasLegacyTitleColumn();
    }

    /** Rows still needing ID_TICKET_TYPE while legacy title column exists. */
    public static function backfillRemaining(): int
    {
        if (!Database::tableExists('base_fullstats') || !self::hasFkColumn()) {
            return 0;
        }
        if (!self::hasLegacyTitleColumn()) {
            return 0;
        }
        return (int)Database::pdo()->query(
            'SELECT COUNT(*) FROM base_fullstats
             WHERE DTSTART > 0 AND (ID_TICKET_TYPE IS NULL OR ID_TICKET_TYPE = 0)'
        )->fetchColumn();
    }

    public static function junkRemaining(): int
    {
        if (!Database::tableExists('base_fullstats')) {
            return 0;
        }
        return (int)Database::pdo()->query(
            'SELECT COUNT(*) FROM base_fullstats WHERE DTSTART = 0'
        )->fetchColumn();
    }

    /**
     * Seed base_fullstats_ticket_types from DISTINCT legacy TICKET_TYPE (majority vote flags).
     *
     * @return array{inserted:int,types:int}
     */
    public static function seedTypes(): array
    {
        if (!FullstatsTicketTypesRepository::tableExists()
            || !self::hasLegacyTitleColumn()
            || !self::columnExists('base_fullstats', 'TICKET_TYPE')
        ) {
            return ['inserted' => 0, 'types' => 0];
        }
        $pdo = Database::pdo();
        $hasOasis = self::columnExists('base_fullstats', 'IS_OASIS');
        $sql = 'SELECT TICKET_TYPE AS ticket_type,
                       MIN(TITLE_FULL) AS title_sample
                FROM base_fullstats
                WHERE TICKET_TYPE <> \'\'
                GROUP BY TICKET_TYPE';
        $types = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $inserted = 0;
        foreach ($types as $t) {
            $ticketType = trim((string)($t['ticket_type'] ?? ''));
            if ($ticketType === '') {
                continue;
            }
            $flags = self::majorityFlags($ticketType, $hasOasis);
            $before = FullstatsTicketTypesRepository::findByType($ticketType);
            $id = FullstatsTicketTypesRepository::upsert(
                $ticketType,
                (string)($t['title_sample'] ?? ''),
                $flags
            );
            if ($id > 0 && $before === null) {
                $inserted++;
            }
        }
        return ['inserted' => $inserted, 'types' => count($types)];
    }

    /**
     * @return array{id_type:int,is_limited:int,is_payer:int,is_oasis:int}
     */
    private static function majorityFlags(string $ticketType, bool $hasOasis): array
    {
        $pdo = Database::pdo();
        $pick = static function (string $col) use ($pdo, $ticketType): int {
            // Prefer non-zero classification when present.
            $st = $pdo->prepare(
                "SELECT `$col` AS v, COUNT(*) AS c
                 FROM base_fullstats
                 WHERE TICKET_TYPE = ? AND `$col` > 0
                 GROUP BY `$col`
                 ORDER BY c DESC, `$col` DESC
                 LIMIT 1"
            );
            $st->execute([$ticketType]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return (int)$row['v'];
            }
            return 0;
        };
        $isOasis = 0;
        if ($hasOasis) {
            $st = $pdo->prepare(
                'SELECT 1 FROM base_fullstats
                 WHERE TICKET_TYPE = ? AND IS_OASIS = 1 LIMIT 1'
            );
            $st->execute([$ticketType]);
            if ($st->fetchColumn()) {
                $isOasis = 1;
            } elseif (mb_stripos($ticketType, 'оазис') !== false
                || mb_stripos($ticketType, 'oasis') !== false
            ) {
                $isOasis = 1;
            } else {
                $st2 = $pdo->prepare(
                    'SELECT 1 FROM base_fullstats
                     WHERE TICKET_TYPE = ? AND IS_OASIS > 0 LIMIT 1'
                );
                $st2->execute([$ticketType]);
                $isOasis = $st2->fetchColumn() ? 2 : 0;
            }
        }
        return [
            'id_type' => $pick('ID_TYPE'),
            'is_limited' => $pick('IS_LIMITED'),
            'is_payer' => $pick('IS_PAYER'),
            'is_oasis' => $isOasis,
        ];
    }

    /**
     * Fill ID_TICKET_TYPE + package fields for a chunk of legacy rows.
     *
     * @return array{updated:int,remaining:int}
     */
    public static function backfillChunk(int $limit = 5000): array
    {
        if (!self::hasLegacyTitleColumn() || !self::hasFkColumn()) {
            return ['updated' => 0, 'remaining' => 0];
        }
        $limit = max(500, min(20000, $limit));
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT ID, TITLE_FULL, TICKET_TYPE, DTSTART
             FROM base_fullstats
             WHERE DTSTART > 0 AND (ID_TICKET_TYPE IS NULL OR ID_TICKET_TYPE = 0)
             ORDER BY ID ASC
             LIMIT ' . $limit
        );
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return ['updated' => 0, 'remaining' => 0];
        }

        $upd = $pdo->prepare(
            'UPDATE base_fullstats
             SET ID_TICKET_TYPE = ?, ONEC_PACKAGE_ID = ?, ONEC_DOC_DATE = ?, TITLE_NOTE = ?
             WHERE ID = ?'
        );
        $typeCache = [];
        $updated = 0;
        foreach ($rows as $r) {
            $ticketType = trim((string)($r['TICKET_TYPE'] ?? ''));
            $parsed = FullstatsTicketTitle::parse(
                (string)($r['TITLE_FULL'] ?? ''),
                $ticketType
            );
            if ($ticketType === '') {
                $ticketType = $parsed['ticket_type'];
            }
            if ($ticketType === '') {
                // Unusable row — mark FK 0 stay; skip by setting a sentinel? Leave for junk delete if dtstart=0 only.
                // Force a placeholder type so finalize can proceed for DTSTART>0 empty type.
                $ticketType = '(empty)';
            }
            if (!isset($typeCache[$ticketType])) {
                $typeCache[$ticketType] = FullstatsTicketTypesRepository::upsert(
                    $ticketType,
                    (string)($r['TITLE_FULL'] ?? '')
                );
            }
            $typeId = (int)$typeCache[$ticketType];
            $upd->execute([
                $typeId,
                (int)$parsed['onec_package_id'],
                $parsed['onec_doc_date'],
                $parsed['title_note'],
                (int)$r['ID'],
            ]);
            $updated++;
        }
        return [
            'updated' => $updated,
            'remaining' => self::backfillRemaining(),
        ];
    }

    /**
     * @return array{deleted:int,remaining:int}
     */
    public static function deleteJunkChunk(int $limit = 25000): array
    {
        if (!Database::tableExists('base_fullstats')) {
            return ['deleted' => 0, 'remaining' => 0];
        }
        $limit = max(1000, min(100000, $limit));
        $deleted = (int)Database::pdo()->exec(
            'DELETE FROM base_fullstats WHERE DTSTART = 0 LIMIT ' . $limit
        );
        return [
            'deleted' => $deleted,
            'remaining' => self::junkRemaining(),
        ];
    }

    /**
     * DROP legacy columns/indexes when backfill is complete.
     *
     * @return array{ok:bool,dropped:bool,message:string}
     */
    public static function finalizeSchema(): array
    {
        if (!Database::tableExists('base_fullstats')) {
            return ['ok' => true, 'dropped' => false, 'message' => 'no table'];
        }
        if (!self::hasLegacyTitleColumn()) {
            return ['ok' => true, 'dropped' => false, 'message' => 'already normalized'];
        }
        if (!self::hasFkColumn()) {
            return ['ok' => false, 'dropped' => false, 'message' => 'ID_TICKET_TYPE missing — run migration 007'];
        }
        $left = self::backfillRemaining();
        if ($left > 0) {
            return ['ok' => false, 'dropped' => false, 'message' => 'backfill remaining=' . $left];
        }
        $junk = self::junkRemaining();
        if ($junk > 0) {
            return ['ok' => false, 'dropped' => false, 'message' => 'junk remaining=' . $junk];
        }

        $pdo = Database::pdo();
        $dropIdx = static function (string $name) use ($pdo): void {
            $st = $pdo->prepare(
                'SELECT 1 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1'
            );
            $st->execute(['base_fullstats', $name]);
            if ($st->fetchColumn()) {
                $pdo->exec('ALTER TABLE base_fullstats DROP INDEX `' . str_replace('`', '``', $name) . '`');
            }
        };
        foreach (['TICKET_TYPE', 'idx_ticket_type', 'idx_is_oasis', 'idx_id_type', 'idx_is_limited', 'idx_is_payer', 'idx_oasis_ticket'] as $idx) {
            $dropIdx($idx);
        }

        $dropCol = static function (string $col) use ($pdo): void {
            if (!FullstatsNormalize::columnExists('base_fullstats', $col)) {
                return;
            }
            $pdo->exec('ALTER TABLE base_fullstats DROP COLUMN `' . str_replace('`', '``', $col) . '`');
        };
        foreach (['TITLE_FULL', 'TICKET_TYPE', 'ID_TYPE', 'IS_LIMITED', 'IS_PAYER'] as $col) {
            $dropCol($col);
        }

        // Shrink IS_OASIS to TINYINT if still INT.
        if (self::columnExists('base_fullstats', 'IS_OASIS')) {
            $st = $pdo->prepare(
                'SELECT DATA_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
            );
            $st->execute(['base_fullstats', 'IS_OASIS']);
            $dt = strtolower((string)$st->fetchColumn());
            if ($dt !== '' && $dt !== 'tinyint') {
                $pdo->exec(
                    'ALTER TABLE base_fullstats
                     MODIFY COLUMN IS_OASIS TINYINT UNSIGNED NOT NULL DEFAULT 0'
                );
            }
        }

        // Reclaim pages after DROP COLUMN (InnoDB may keep old size until rebuild).
        try {
            $st = $pdo->query('ALTER TABLE base_fullstats ENGINE=InnoDB');
            if ($st instanceof PDOStatement) {
                while ($st->fetch()) {
                    // drain status rows
                }
            }
        } catch (Throwable $e) {
            // Non-fatal — data already normalized.
        }

        FullstatsRepository::clearDayCache();
        return ['ok' => true, 'dropped' => true, 'message' => 'legacy columns dropped'];
    }
}
