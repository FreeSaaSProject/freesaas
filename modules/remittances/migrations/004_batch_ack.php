<?php
declare(strict_types=1);

/**
 * Acknowledgement of a mismatch or unparsed remittance: the Δ stays visible,
 * the header chip drops after staff mark that they know about the situation.
 */
return static function (PDO $pdo): void {
    $cols = [
        'ACK' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
        'ACK_FINGERPRINT' => "VARCHAR(80) NOT NULL DEFAULT ''",
    ];
    foreach ($cols as $col => $ddl) {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $st->execute(['base_remittance_batches', $col]);
        if ((int)$st->fetchColumn() > 0) {
            continue;
        }
        $pdo->exec('ALTER TABLE base_remittance_batches ADD COLUMN `' . $col . '` ' . $ddl);
    }
};
