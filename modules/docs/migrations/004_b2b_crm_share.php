<?php
declare(strict_types=1);

/**
 * B2B CRM links (ID_COMPANY, ID_DEAL) and public client share/acknowledgement columns on base_doc_instances.
 */
return static function (PDO $pdo): void {
    $cols = static function (string $table) use ($pdo): array {
        $st = $pdo->query('SHOW COLUMNS FROM ' . $table);
        return array_map(static fn(array $r): string => (string)$r['Field'], $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : []);
    };
    $indexes = static function (string $table) use ($pdo): array {
        $st = $pdo->query('SHOW INDEX FROM ' . $table);
        return array_map(static fn(array $r): string => (string)$r['Key_name'], $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : []);
    };

    $have = $cols('base_doc_instances');
    $add = [
        'ID_COMPANY' => 'ADD COLUMN ID_COMPANY INT UNSIGNED NOT NULL DEFAULT 0 AFTER ID_CLIENT',
        'ID_DEAL' => 'ADD COLUMN ID_DEAL INT UNSIGNED NOT NULL DEFAULT 0 AFTER ID_COMPANY',
        'SHARE_TOKEN' => 'ADD COLUMN SHARE_TOKEN VARCHAR(64) NULL DEFAULT NULL AFTER HASH_EXT',
        'SHARE_EXPIRE' => 'ADD COLUMN SHARE_EXPIRE INT UNSIGNED NOT NULL DEFAULT 0 AFTER SHARE_TOKEN',
        'DT_CLIENT_ACK' => 'ADD COLUMN DT_CLIENT_ACK INT UNSIGNED NOT NULL DEFAULT 0 AFTER SHARE_EXPIRE',
        'CLIENT_ACK_NAME' => "ADD COLUMN CLIENT_ACK_NAME VARCHAR(255) NOT NULL DEFAULT '' AFTER DT_CLIENT_ACK",
        'CLIENT_ACK_IP' => "ADD COLUMN CLIENT_ACK_IP VARCHAR(64) NOT NULL DEFAULT '' AFTER CLIENT_ACK_NAME",
        'CLIENT_ACK_NOTE' => 'ADD COLUMN CLIENT_ACK_NOTE TEXT NULL AFTER CLIENT_ACK_IP',
    ];
    foreach ($add as $col => $ddl) {
        if (!in_array($col, $have, true)) {
            $pdo->exec('ALTER TABLE base_doc_instances ' . $ddl);
        }
    }

    $haveIdx = $indexes('base_doc_instances');
    if (!in_array('idx_doc_inst_company', $haveIdx, true)) {
        $pdo->exec('ALTER TABLE base_doc_instances ADD INDEX idx_doc_inst_company (ID_COMPANY)');
    }
    if (!in_array('idx_doc_inst_deal', $haveIdx, true)) {
        $pdo->exec('ALTER TABLE base_doc_instances ADD INDEX idx_doc_inst_deal (ID_DEAL)');
    }
    if (!in_array('uniq_doc_inst_share_token', $haveIdx, true)) {
        $pdo->exec('ALTER TABLE base_doc_instances ADD UNIQUE INDEX uniq_doc_inst_share_token (SHARE_TOKEN)');
    }
};
