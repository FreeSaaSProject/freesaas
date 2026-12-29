<?php
declare(strict_types=1);

/** Tochka closing documents (act, UPD) created from a docs instance. */
return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS base_docs_tochka_closing (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ID_INSTANCE INT UNSIGNED NOT NULL,
            KIND VARCHAR(16) NOT NULL,
            DOCUMENT_ID VARCHAR(64) NOT NULL DEFAULT \'\',
            PARENT_DOCUMENT_ID VARCHAR(64) NOT NULL DEFAULT \'\',
            CUSTOMER_CODE VARCHAR(32) NOT NULL DEFAULT \'\',
            DOC_NUMBER VARCHAR(64) NOT NULL DEFAULT \'\',
            DOC_DATE VARCHAR(10) NOT NULL DEFAULT \'\',
            TOTAL_AMOUNT DECIMAL(14,2) NOT NULL DEFAULT 0,
            DT_CREATE INT UNSIGNED NOT NULL DEFAULT 0,
            DT_UPDATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_docs_tochka_closing (ID_INSTANCE, KIND),
            KEY idx_docs_tochka_closing_update (DT_UPDATE)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};
