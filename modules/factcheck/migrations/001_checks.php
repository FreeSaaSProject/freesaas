<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS base_fact_checks (
        ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
        OWNER_USER_ID INT UNSIGNED NOT NULL,
        DT INT UNSIGNED NOT NULL,
        RESULT MEDIUMTEXT NOT NULL,
        PRIMARY KEY (ID),
        KEY idx_fact_checks_owner (OWNER_USER_ID, DT)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
