<?php
declare(strict_types=1);

/**
 * Per-type materials COGS mode for finance/abcd:
 * 1 = norms (standard consumption), 0 = actual (sticker writeoffs).
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_procedure_types')) {
        return;
    }
    if (Database::columnExists('base_procedure_types', 'COGS_MODE')) {
        return;
    }
    $pdo->exec(
        'ALTER TABLE `base_procedure_types`
         ADD COLUMN `COGS_MODE` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1
         COMMENT \'1=norms, 0=actual writeoffs\' AFTER `CONS_REQ_AMO`'
    );
};
