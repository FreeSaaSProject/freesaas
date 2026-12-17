<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return static function (PDO $pdo): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    $pdo->exec("CREATE TABLE IF NOT EXISTS base_cascades_definitions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(255) NOT NULL DEFAULT '',
        mode VARCHAR(16) NOT NULL DEFAULT 'wait',
        steps TEXT NULL,
        wahelp_name VARCHAR(48) NOT NULL DEFAULT '',
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT UNSIGNED NOT NULL DEFAULT 0,
        updated_by INT UNSIGNED NOT NULL DEFAULT 0,
        created_at INT UNSIGNED NOT NULL DEFAULT 0,
        updated_at INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (id)
    ) $opts");

    // Запуск каскада для одного получателя. Шаги и название копируются при запуске (правка каскада не ломает идущие).
    // STATUS: running | done (подтверждено/отправлено) | unconfirmed (шаги кончились без подтверждения) | failed | canceled.
    // MSG_ID — текущее сообщение (base_wahelp_messages.id) на шаге STEP; SMS_ID — base_sms24_messages.id.
    $pdo->exec("CREATE TABLE IF NOT EXISTS base_cascades_runs (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        cascade_id INT UNSIGNED NOT NULL DEFAULT 0,
        cascade_name VARCHAR(255) NOT NULL DEFAULT '',
        mode VARCHAR(16) NOT NULL DEFAULT 'wait',
        steps TEXT NULL,
        wahelp_name VARCHAR(48) NOT NULL DEFAULT '',
        client_id INT UNSIGNED NOT NULL DEFAULT 0,
        deal_id INT UNSIGNED NOT NULL DEFAULT 0,
        phone VARCHAR(32) NOT NULL DEFAULT '',
        text MEDIUMTEXT NULL,
        template_id INT UNSIGNED NOT NULL DEFAULT 0,
        step INT NOT NULL DEFAULT -1,
        status VARCHAR(16) NOT NULL DEFAULT 'running',
        next_at INT UNSIGNED NOT NULL DEFAULT 0,
        step_at INT UNSIGNED NOT NULL DEFAULT 0,
        msg_id INT UNSIGNED NOT NULL DEFAULT 0,
        contact_id INT UNSIGNED NOT NULL DEFAULT 0,
        sms_id INT UNSIGNED NOT NULL DEFAULT 0,
        result VARCHAR(255) NOT NULL DEFAULT '',
        author_user_id INT UNSIGNED NOT NULL DEFAULT 0,
        created_at INT UNSIGNED NOT NULL DEFAULT 0,
        updated_at INT UNSIGNED NOT NULL DEFAULT 0,
        finished_at INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        KEY idx_wahelp_run_status (status, next_at),
        KEY idx_wahelp_run_client (client_id),
        KEY idx_wahelp_run_created (created_at)
    ) $opts");

    // Журнал шагов: что сделали и почему перешли дальше.
    $pdo->exec("CREATE TABLE IF NOT EXISTS base_cascades_log (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        run_id INT UNSIGNED NOT NULL DEFAULT 0,
        step INT NOT NULL DEFAULT 0,
        channel VARCHAR(255) NOT NULL DEFAULT '',
        action VARCHAR(24) NOT NULL DEFAULT '',
        note VARCHAR(500) NOT NULL DEFAULT '',
        created_at INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        KEY idx_wahelp_clog_run (run_id, id)
    ) $opts");

    Database::clearSchemaCache();
};
