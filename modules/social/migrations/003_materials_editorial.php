<?php
declare(strict_types=1);

/**
 * Editorial moderation, summary, provenance, priority/kind/tags, thematic series.
 */
return static function (PDO $pdo): void {
    $cols = [
        'SUMMARY' => "TEXT NULL",
        'EDITORIAL_STATUS' => "VARCHAR(32) NOT NULL DEFAULT 'unreviewed'",
        'EDITORIAL_REASON' => "TEXT NULL",
        'PRIORITY' => "SMALLINT NOT NULL DEFAULT 0",
        'MATERIAL_KIND' => "VARCHAR(64) NOT NULL DEFAULT ''",
        'TAGS_JSON' => "TEXT NULL",
        'SOURCE_AGENT' => "VARCHAR(128) NOT NULL DEFAULT ''",
        'SOURCE_SESSION_REF' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'SOURCE_REPOSITORY' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'SOURCE_COMMIT' => "VARCHAR(64) NOT NULL DEFAULT ''",
        'SOURCE_MODULE' => "VARCHAR(64) NOT NULL DEFAULT ''",
    ];
    foreach ($cols as $name => $ddl) {
        $st = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'base_social_materials'
               AND COLUMN_NAME = " . $pdo->quote($name)
        );
        if ($st && (int)$st->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE `base_social_materials` ADD COLUMN `' . $name . '` ' . $ddl);
        }
    }

    $idx = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'base_social_materials'
           AND INDEX_NAME = 'idx_social_mat_editorial'"
    );
    if ($idx && (int)$idx->fetchColumn() === 0) {
        $pdo->exec(
            'ALTER TABLE `base_social_materials`
             ADD INDEX `idx_social_mat_editorial` (`EDITORIAL_STATUS`, `PRIORITY`, `DT_UPDATE`)'
        );
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_series` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `TITLE` VARCHAR(255) NOT NULL DEFAULT '',
            `DESCRIPTION` TEXT NULL,
            `AUDIENCE` VARCHAR(255) NOT NULL DEFAULT '',
            `ENABLED` TINYINT(1) NOT NULL DEFAULT 1,
            `NUM` INT NOT NULL DEFAULT 0,
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `DT_UPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            INDEX (`ENABLED`, `NUM`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_series_materials` (
            `SERIES_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `MATERIAL_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `NUM` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`SERIES_ID`, `MATERIAL_ID`),
            INDEX (`MATERIAL_ID`),
            INDEX (`SERIES_ID`, `NUM`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
