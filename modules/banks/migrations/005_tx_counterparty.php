<?php
declare(strict_types=1);

/** Counterparty of a bank transaction, kept apart from the editable move description. */
return static function (PDO $pdo): void {
    $cols = array_map('strtoupper', $pdo->query('SHOW COLUMNS FROM base_bank_tx_map')->fetchAll(PDO::FETCH_COLUMN));
    if (!in_array('COUNTERPARTY_NAME', $cols, true)) {
        $pdo->exec("ALTER TABLE base_bank_tx_map ADD COLUMN COUNTERPARTY_NAME VARCHAR(255) NOT NULL DEFAULT ''");
    }
    if (!in_array('COUNTERPARTY_INN', $cols, true)) {
        $pdo->exec("ALTER TABLE base_bank_tx_map ADD COLUMN COUNTERPARTY_INN VARCHAR(40) NOT NULL DEFAULT ''");
    }
};
