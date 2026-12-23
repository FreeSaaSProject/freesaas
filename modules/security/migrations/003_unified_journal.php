<?php
declare(strict_types=1);

/**
 * Unified journal: base_journal + base_journal_detail.
 * Copies base_security_events, base_agentlog and base_activity_log, then drops those three tables.
 * Rollups and the target dictionary stay; security becomes their owner.
 */
return static function (PDO $pdo): void {
    $exists = static function (string $table) use ($pdo): bool {
        $st = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
        );
        $st->execute([$table]);

        return (bool)$st->fetchColumn();
    };
    $count = static function (string $sql) use ($pdo): int {
        return (int)$pdo->query($sql)->fetchColumn();
    };

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_journal` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `created_at` DATETIME NOT NULL,
            `stream` ENUM('security','agent','activity') NOT NULL,
            `actor` ENUM('human','agent','agent_token','system') NOT NULL DEFAULT 'human',
            `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `type` VARCHAR(64) NOT NULL,
            `severity` ENUM('info','warn','alert') NOT NULL DEFAULT 'info',
            `ok` TINYINT(1) NOT NULL DEFAULT 1,
            `uid` CHAR(32) NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_uid` (`uid`),
            KEY `idx_created` (`created_at`),
            KEY `idx_stream_created` (`stream`, `created_at`),
            KEY `idx_user_created` (`user_id`, `created_at`),
            KEY `idx_type_created` (`type`, `created_at`),
            KEY `idx_stream_user_created` (`stream`, `user_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_journal_detail` (
            `journal_id` BIGINT UNSIGNED NOT NULL,
            `ip` VARCHAR(45) NOT NULL DEFAULT '',
            `subject` VARCHAR(190) NOT NULL DEFAULT '',
            `data_json` TEXT NULL,
            `agent_label` VARCHAR(190) NOT NULL DEFAULT '',
            `op_id` VARCHAR(190) NOT NULL DEFAULT '',
            `method` VARCHAR(10) NOT NULL DEFAULT '',
            `path` VARCHAR(255) NOT NULL DEFAULT '',
            `side_effect` VARCHAR(8) NOT NULL DEFAULT '',
            `error_code` VARCHAR(190) NOT NULL DEFAULT '',
            `meta_json` MEDIUMTEXT NULL,
            `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
            `target_id` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `op` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `entity_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `cnt` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            `channel` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`journal_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_activity_targets` (
            `ID` SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `MODULE` VARCHAR(32) NOT NULL,
            `ENTITY` VARCHAR(32) NOT NULL,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_module_entity` (`MODULE`, `ENTITY`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_activity_days` (
            `YMD` DATE NOT NULL,
            `ID_USER` INT UNSIGNED NOT NULL,
            `FIRST_TS` INT UNSIGNED NOT NULL DEFAULT 0,
            `LAST_TS` INT UNSIGNED NOT NULL DEFAULT 0,
            `SPAN_MIN` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `ACTIVE_MIN` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `TOTAL_ACTIONS` INT UNSIGNED NOT NULL DEFAULT 0,
            `VIEWS_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `CREATES_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATES_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `DELETES_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `CALLS_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `CLIENTS_TOUCHED` INT UNSIGNED NOT NULL DEFAULT 0,
            `DEALS_TOUCHED` INT UNSIGNED NOT NULL DEFAULT 0,
            `ENTITIES_TOUCHED` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`YMD`, `ID_USER`),
            KEY `idx_user_ymd` (`ID_USER`, `YMD`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_activity_daily` (
            `YMD` DATE NOT NULL,
            `ID_USER` INT UNSIGNED NOT NULL,
            `ID_TARGET` SMALLINT UNSIGNED NOT NULL,
            `OP` TINYINT UNSIGNED NOT NULL,
            `EVENTS_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UNIQUE_ENTITIES` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`YMD`, `ID_USER`, `ID_TARGET`, `OP`),
            KEY `idx_user_ymd` (`ID_USER`, `YMD`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $opType = [
        1 => 'activity.view',
        2 => 'activity.create',
        3 => 'activity.update',
        4 => 'activity.delete',
        5 => 'activity.call_in',
        6 => 'activity.call_out',
        7 => 'activity.status_change',
        8 => 'activity.comment',
        9 => 'activity.bulk',
    ];

    if ($exists('base_security_events')) {
        $src = $count('SELECT COUNT(*) FROM `base_security_events`');
        $have = $count("SELECT COUNT(*) FROM `base_journal` WHERE `stream` = 'security'");
        if ($src === 0) {
            $pdo->exec('DROP TABLE `base_security_events`');
        } else {
        if ($have === 0 && $src > 0) {
            $hasUid = false;
            $col = $pdo->query("SHOW COLUMNS FROM `base_security_events` LIKE 'uid'")->fetch();
            $hasUid = (bool)$col;
            $last = 0;
            $insJ = $pdo->prepare(
                'INSERT INTO `base_journal` (`created_at`, `stream`, `actor`, `user_id`, `type`, `severity`, `ok`, `uid`)
                 VALUES (?, \'security\', ?, ?, ?, ?, 1, ?)'
            );
            $insD = $pdo->prepare(
                'INSERT INTO `base_journal_detail` (`journal_id`, `ip`, `subject`, `data_json`) VALUES (?, ?, ?, ?)'
            );
            while (true) {
                $sql = 'SELECT `id`, `created_at`, `type`, `severity`, `user_id`, `ip`, `subject`, `data_json`'
                    . ($hasUid ? ', `uid`' : '')
                    . ' FROM `base_security_events` WHERE `id` > ? ORDER BY `id` ASC LIMIT 500';
                $st = $pdo->prepare($sql);
                $st->execute([$last]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
                if ($rows === []) {
                    break;
                }
                foreach ($rows as $r) {
                    $last = (int)$r['id'];
                    $uid = $hasUid ? trim((string)($r['uid'] ?? '')) : '';
                    $userId = (int)$r['user_id'];
                    $insJ->execute([
                        (string)$r['created_at'],
                        $userId > 0 ? 'human' : 'system',
                        $userId,
                        (string)$r['type'],
                        (string)$r['severity'],
                        $uid !== '' ? $uid : null,
                    ]);
                    $insD->execute([
                        (int)$pdo->lastInsertId(),
                        (string)$r['ip'],
                        (string)$r['subject'],
                        $r['data_json'],
                    ]);
                }
            }
        }
        $have = $count("SELECT COUNT(*) FROM `base_journal` WHERE `stream` = 'security'");
        if ($have !== $src) {
            throw new RuntimeException('security journal migrate count mismatch: source ' . $src . ', journal ' . $have);
        }
        $pdo->exec('DROP TABLE `base_security_events`');
        }
    }

    if ($exists('base_agentlog')) {
        $src = $count('SELECT COUNT(*) FROM `base_agentlog`');
        $have = $count("SELECT COUNT(*) FROM `base_journal` WHERE `stream` = 'agent'");
        if ($src === 0) {
            $pdo->exec('DROP TABLE `base_agentlog`');
        } else {
        if ($have === 0 && $src > 0) {
            $last = 0;
            $insJ = $pdo->prepare(
                'INSERT INTO `base_journal` (`created_at`, `stream`, `actor`, `user_id`, `type`, `severity`, `ok`, `uid`)
                 VALUES (?, \'agent\', \'agent\', ?, \'agent.tool\', ?, ?, NULL)'
            );
            $insD = $pdo->prepare(
                'INSERT INTO `base_journal_detail`
                    (`journal_id`, `agent_label`, `op_id`, `method`, `path`, `side_effect`, `error_code`, `meta_json`, `duration_ms`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            while (true) {
                $st = $pdo->prepare(
                    'SELECT `id`, `created_at`, `user_id`, `agent_label`, `op_id`, `method`, `path`,
                            `side_effect`, `ok`, `error_code`, `meta_json`, `duration_ms`
                     FROM `base_agentlog` WHERE `id` > ? ORDER BY `id` ASC LIMIT 500'
                );
                $st->execute([$last]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
                if ($rows === []) {
                    break;
                }
                foreach ($rows as $r) {
                    $last = (int)$r['id'];
                    $ok = (int)$r['ok'] === 1 ? 1 : 0;
                    $insJ->execute([
                        (string)$r['created_at'],
                        (int)$r['user_id'],
                        $ok === 1 ? 'info' : 'warn',
                        $ok,
                    ]);
                    $insD->execute([
                        (int)$pdo->lastInsertId(),
                        (string)$r['agent_label'],
                        (string)$r['op_id'],
                        (string)$r['method'],
                        (string)$r['path'],
                        (string)$r['side_effect'],
                        (string)$r['error_code'],
                        $r['meta_json'],
                        (int)$r['duration_ms'],
                    ]);
                }
            }
        }
        $have = $count("SELECT COUNT(*) FROM `base_journal` WHERE `stream` = 'agent'");
        if ($have !== $src) {
            throw new RuntimeException('agent journal migrate count mismatch: source ' . $src . ', journal ' . $have);
        }
        $pdo->exec('DROP TABLE `base_agentlog`');
        }
    }

    if ($exists('base_activity_log')) {
        $src = $count('SELECT COUNT(*) FROM `base_activity_log`');
        $have = $count("SELECT COUNT(*) FROM `base_journal` WHERE `stream` = 'activity'");
        if ($src === 0) {
            $pdo->exec('DROP TABLE `base_activity_log`');
        } else {
        if ($have === 0 && $src > 0) {
            $last = 0;
            $insJ = $pdo->prepare(
                'INSERT INTO `base_journal` (`created_at`, `stream`, `actor`, `user_id`, `type`, `severity`, `ok`, `uid`)
                 VALUES (FROM_UNIXTIME(?), \'activity\', ?, ?, ?, \'info\', 1, NULL)'
            );
            $insD = $pdo->prepare(
                'INSERT INTO `base_journal_detail`
                    (`journal_id`, `target_id`, `op`, `entity_id`, `cnt`, `channel`)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            while (true) {
                $st = $pdo->prepare(
                    'SELECT `ID`, `TS`, `ID_USER`, `ID_TARGET`, `OP`, `ID_ENTITY`, `CNT`, `CHANNEL`
                     FROM `base_activity_log` WHERE `ID` > ? ORDER BY `ID` ASC LIMIT 500'
                );
                $st->execute([$last]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
                if ($rows === []) {
                    break;
                }
                foreach ($rows as $r) {
                    $last = (int)$r['ID'];
                    $channel = (int)$r['CHANNEL'];
                    $op = (int)$r['OP'];
                    $insJ->execute([
                        (int)$r['TS'],
                        $channel === 2 ? 'agent' : 'human',
                        (int)$r['ID_USER'],
                        $opType[$op] ?? 'activity.update',
                    ]);
                    $insD->execute([
                        (int)$pdo->lastInsertId(),
                        (int)$r['ID_TARGET'],
                        $op,
                        (int)$r['ID_ENTITY'],
                        max(1, (int)$r['CNT']),
                        $channel,
                    ]);
                }
            }
        }
        $have = $count("SELECT COUNT(*) FROM `base_journal` WHERE `stream` = 'activity'");
        if ($have !== $src) {
            throw new RuntimeException('activity journal migrate count mismatch: source ' . $src . ', journal ' . $have);
        }
        $pdo->exec('DROP TABLE `base_activity_log`');
        }
    }

    $pdo->exec('DROP VIEW IF EXISTS `base_journal_activity`');
    $pdo->exec(
        "CREATE VIEW `base_journal_activity` AS
         SELECT j.`id` AS `ID`,
                UNIX_TIMESTAMP(j.`created_at`) AS `TS`,
                j.`user_id` AS `ID_USER`,
                d.`target_id` AS `ID_TARGET`,
                d.`op` AS `OP`,
                d.`entity_id` AS `ID_ENTITY`,
                d.`cnt` AS `CNT`,
                d.`channel` AS `CHANNEL`
         FROM `base_journal` j
         INNER JOIN `base_journal_detail` d ON d.`journal_id` = j.`id`
         WHERE j.`stream` = 'activity'"
    );
};
