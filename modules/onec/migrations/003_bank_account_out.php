<?php
declare(strict_types=1);

/** Separate ledger account for outgoing bank payments. 0 keeps the shared cash account. */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_onec_connections')) {
        return;
    }
    if (!Database::columnExists('base_onec_connections', 'LEDGER_ACCOUNT_OUT_ID')) {
        $pdo->exec('ALTER TABLE base_onec_connections ADD COLUMN LEDGER_ACCOUNT_OUT_ID INT UNSIGNED NOT NULL DEFAULT 0');
    }
};
