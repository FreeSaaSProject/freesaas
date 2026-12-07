<?php
declare(strict_types=1);

/**
 * Generalized Google event links (task|event|order|availability), mirrors, queue kind, sync token.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS base_gcal_links (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            KIND VARCHAR(32) NOT NULL DEFAULT \'task\',
            SOURCE_ID INT UNSIGNED NOT NULL DEFAULT 0,
            ID_USER INT UNSIGNED NOT NULL DEFAULT 0,
            ACTIVE_CALENDAR_ID VARCHAR(255) NOT NULL DEFAULT \'\',
            DONE_CALENDAR_ID VARCHAR(255) NOT NULL DEFAULT \'\',
            EVENT_ID VARCHAR(255) NOT NULL DEFAULT \'\',
            EVENT_ETAG VARCHAR(255) NOT NULL DEFAULT \'\',
            SLOT_INDEX INT NOT NULL DEFAULT 0,
            SYNC_HASH VARCHAR(64) NOT NULL DEFAULT \'\',
            LAST_SYNC_DIR VARCHAR(32) NOT NULL DEFAULT \'none\',
            DT_UPDATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uniq_kind_source_user (KIND, SOURCE_ID, ID_USER),
            KEY idx_kind_source (KIND, SOURCE_ID),
            KEY idx_event (EVENT_ID),
            KEY idx_user (ID_USER)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    if (Database::tableExists('base_gcal_task_links')) {
        $cnt = (int)$pdo->query('SELECT COUNT(*) FROM base_gcal_links')->fetchColumn();
        if ($cnt === 0) {
            try {
                $pdo->exec(
                    'INSERT INTO base_gcal_links
                     (KIND, SOURCE_ID, ID_USER, ACTIVE_CALENDAR_ID, DONE_CALENDAR_ID, EVENT_ID, EVENT_ETAG,
                      SLOT_INDEX, SYNC_HASH, LAST_SYNC_DIR, DT_UPDATE)
                     SELECT \'task\', ID_TASK, ID_USER, ACTIVE_CALENDAR_ID, DONE_CALENDAR_ID, EVENT_ID, EVENT_ETAG,
                            SLOT_INDEX, SYNC_HASH, LAST_SYNC_DIR, DT_UPDATE
                     FROM base_gcal_task_links'
                );
            } catch (Throwable $e) {
                // ignore partial legacy mismatch
            }
        }
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS base_gcal_mirrors (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ID_NEWS INT UNSIGNED NOT NULL DEFAULT 0,
            ID_USER INT UNSIGNED NOT NULL DEFAULT 0,
            REMOTE_INSTANCE VARCHAR(64) NOT NULL DEFAULT \'\',
            REMOTE_EVENT_ID VARCHAR(255) NOT NULL DEFAULT \'\',
            CALENDAR_ID VARCHAR(255) NOT NULL DEFAULT \'\',
            ALLOW_PARALLEL TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            LAST_HASH VARCHAR(64) NOT NULL DEFAULT \'\',
            DT_UPDATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uniq_user_remote (ID_USER, REMOTE_EVENT_ID),
            KEY idx_news (ID_NEWS),
            KEY idx_instance (REMOTE_INSTANCE)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    if (Database::tableExists('base_gcal_sync_queue') && !Database::columnExists('base_gcal_sync_queue', 'KIND')) {
        $pdo->exec(
            'ALTER TABLE `base_gcal_sync_queue`
             ADD COLUMN `KIND` VARCHAR(32) NOT NULL DEFAULT \'task\' AFTER `ID`,
             ADD KEY `idx_kind_source` (`KIND`, `ID_TASK`)'
        );
    }

    if (Database::tableExists('base_gcal_tokens') && !Database::columnExists('base_gcal_tokens', 'SYNC_TOKEN')) {
        $pdo->exec(
            'ALTER TABLE `base_gcal_tokens`
             ADD COLUMN `SYNC_TOKEN` VARCHAR(512) NOT NULL DEFAULT \'\' AFTER `DONE_CALENDAR_ID`'
        );
    }
};
