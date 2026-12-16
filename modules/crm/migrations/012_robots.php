<?php
declare(strict_types=1);

/** CRM robots MVP: «on stage entered → action» rules. */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_crm_robots (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            pipeline_id INT UNSIGNED NOT NULL DEFAULT 0,
            stage_id INT UNSIGNED NOT NULL DEFAULT 0,
            action_kind VARCHAR(32) NOT NULL DEFAULT '',
            config_json MEDIUMTEXT NULL,
            enabled TINYINT(1) NOT NULL DEFAULT 1,
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_crm_robot_stage (stage_id, enabled),
            KEY idx_crm_robot_pipe (pipeline_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
