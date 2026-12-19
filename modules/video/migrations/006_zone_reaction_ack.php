<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Cascade ack / level fields on alerts; post ZONE_STATE column for monitoring UI.
 */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_video_alerts')) {
        $cols = [
            'LEVEL' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'ACK_BY' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'ACK_AT' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'ACK_CHANNEL' => 'VARCHAR(32) NOT NULL DEFAULT \'\'',
            'ACK_OUTCOME' => 'VARCHAR(32) NOT NULL DEFAULT \'\'',
            'POST_ID' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        ];
        foreach ($cols as $name => $definition) {
            if (!Database::columnExists('base_video_alerts', $name)) {
                $pdo->exec('ALTER TABLE `base_video_alerts` ADD COLUMN `' . $name . '` ' . $definition);
                Database::clearSchemaCache();
            }
        }
        $idx = $pdo->query("SHOW INDEX FROM `base_video_alerts` WHERE Key_name = 'idx_video_alerts_level'")->fetchAll();
        if ($idx === []) {
            $pdo->exec('ALTER TABLE `base_video_alerts` ADD KEY `idx_video_alerts_level` (`LEVEL`, `STATE`, `DT`)');
        }
        $idx2 = $pdo->query("SHOW INDEX FROM `base_video_alerts` WHERE Key_name = 'idx_video_alerts_post'")->fetchAll();
        if ($idx2 === []) {
            $pdo->exec('ALTER TABLE `base_video_alerts` ADD KEY `idx_video_alerts_post` (`POST_ID`, `DT`)');
        }
    }

    if (Database::tableExists('base_video_posts') && !Database::columnExists('base_video_posts', 'ZONE_STATE')) {
        $pdo->exec(
            "ALTER TABLE `base_video_posts` ADD COLUMN `ZONE_STATE` VARCHAR(32) NOT NULL DEFAULT 'present'"
        );
        Database::clearSchemaCache();
    }

    if (Database::tableExists('base_video_models') && !Database::columnExists('base_video_models', 'BACKEND')) {
        $pdo->exec(
            "ALTER TABLE `base_video_models` ADD COLUMN `BACKEND` VARCHAR(32) NOT NULL DEFAULT 'yolo'"
        );
        Database::clearSchemaCache();
    }
};
