<?php
declare(strict_types=1);

/**
 * DROP legacy fullstats VARCHAR/enum columns when backfill is already complete
 * (empty DB / fresh install). On live data with pending rows, no-op — LongJob
 * terminals.fullstats_normalize performs finalizeSchema() at the end.
 */
return static function (PDO $pdo): void {
    unset($pdo);
    if (!Database::tableExists('base_fullstats')) {
        return;
    }
    if (!class_exists('FullstatsNormalize', false)) {
        require_once dirname(__DIR__) . '/lib/FullstatsNormalize.php';
    }
    if (!FullstatsNormalize::hasLegacyTitleColumn()) {
        return;
    }
    if (FullstatsNormalize::backfillRemaining() > 0 || FullstatsNormalize::junkRemaining() > 0) {
        // Pending data — LongJob owns finalize. Do not throw (would block migrate/smoke).
        return;
    }
    FullstatsNormalize::finalizeSchema();
};
