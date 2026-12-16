<?php
declare(strict_types=1);

/**
 * Link FreeSaaS docs instances to Tochka Invoice documentId + payment status.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS base_docs_tochka_invoices (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ID_INSTANCE INT UNSIGNED NOT NULL,
            ID_CONNECTION INT UNSIGNED NOT NULL DEFAULT 0,
            DOCUMENT_ID VARCHAR(64) NOT NULL DEFAULT \'\',
            STATUS VARCHAR(64) NOT NULL DEFAULT \'\',
            PAYMENT_STATUS VARCHAR(64) NOT NULL DEFAULT \'\',
            NDS_KIND VARCHAR(32) NOT NULL DEFAULT \'\',
            TOTAL_AMOUNT DECIMAL(14,2) NOT NULL DEFAULT 0,
            TOTAL_NDS DECIMAL(14,2) NOT NULL DEFAULT 0,
            META_JSON MEDIUMTEXT NULL,
            LAST_ERROR VARCHAR(500) NOT NULL DEFAULT \'\',
            DT_CREATE INT UNSIGNED NOT NULL DEFAULT 0,
            DT_UPDATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_docs_tochka_instance (ID_INSTANCE),
            KEY idx_docs_tochka_document (DOCUMENT_ID),
            KEY idx_docs_tochka_status (STATUS)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};
