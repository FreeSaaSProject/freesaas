<?php
declare(strict_types=1);

/**
 * Multi-manager hierarchy (human + digital managers), trigger dedupe/cooldown,
 * and server-enforced Dry Run recommendations journal.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_ai_emp_managers` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `EMPLOYEE_ID` INT UNSIGNED NOT NULL,
            `MANAGER_USER_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `MANAGER_EMPLOYEE_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `TRIGGERS_JSON` TEXT NULL,
            `COOLDOWN_SEC` INT UNSIGNED NOT NULL DEFAULT 300,
            `DRY_RUN` TINYINT UNSIGNED NOT NULL DEFAULT 1,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_emp_mgr` (`EMPLOYEE_ID`, `MANAGER_USER_ID`, `MANAGER_EMPLOYEE_ID`),
            KEY `idx_emp` (`EMPLOYEE_ID`),
            KEY `idx_mgr_emp` (`MANAGER_EMPLOYEE_ID`),
            KEY `idx_mgr_user` (`MANAGER_USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_ai_emp_recommendations` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `MANAGER_EMPLOYEE_ID` INT UNSIGNED NOT NULL,
            `TARGET_EMPLOYEE_ID` INT UNSIGNED NOT NULL,
            `KIND` VARCHAR(32) NOT NULL DEFAULT 'other',
            `ENTITY_TYPE` VARCHAR(32) NOT NULL DEFAULT '',
            `ENTITY_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `PROPOSED_ACTION` VARCHAR(64) NOT NULL DEFAULT '',
            `PAYLOAD_JSON` MEDIUMTEXT NULL,
            `RATIONALE_MD` TEXT NULL,
            `STATUS` VARCHAR(16) NOT NULL DEFAULT 'pending',
            `HUMAN_DECISION` VARCHAR(64) NOT NULL DEFAULT '',
            `HUMAN_USER_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `RESOLVED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            KEY `idx_mgr_status` (`MANAGER_EMPLOYEE_ID`, `STATUS`, `CREATED_AT`),
            KEY `idx_target` (`TARGET_EMPLOYEE_ID`, `CREATED_AT`),
            KEY `idx_entity` (`ENTITY_TYPE`, `ENTITY_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_ai_emp_trigger_dedupe` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `MANAGER_EMPLOYEE_ID` INT UNSIGNED NOT NULL,
            `TRIGGER_KEY` VARCHAR(48) NOT NULL,
            `ENTITY_KEY` VARCHAR(128) NOT NULL,
            `LAST_FIRED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_mgr_trig_ent` (`MANAGER_EMPLOYEE_ID`, `TRIGGER_KEY`, `ENTITY_KEY`),
            KEY `idx_fired` (`LAST_FIRED_AT`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    if (Database::tableExists('base_ai_emp_task_leases')
        && !Database::columnExists('base_ai_emp_task_leases', 'SOURCE_KIND')
    ) {
        $pdo->exec(
            "ALTER TABLE `base_ai_emp_task_leases`
             ADD COLUMN `SOURCE_KIND` VARCHAR(32) NOT NULL DEFAULT ''"
        );
    }

    Database::clearSchemaCache();
};
