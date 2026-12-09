<?php
declare(strict_types=1);

/**
 * Social editorial hub: materials → posts → channels → outbox + assets/hashtags/policy/journal.
 * Metrics table is a stub for a later analytics phase (external ids live on outbox).
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_materials` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `TITLE` VARCHAR(255) NOT NULL DEFAULT '',
            `DESCRIPTION` TEXT NULL,
            `SOURCE_TEXT` MEDIUMTEXT NULL,
            `SOURCES_JSON` MEDIUMTEXT NULL,
            `EDITORIAL_NOTES` TEXT NULL,
            `STATUS` VARCHAR(32) NOT NULL DEFAULT 'idea',
            `AUTHOR_TYPE` VARCHAR(32) NOT NULL DEFAULT 'user',
            `AUTHOR_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `DT_UPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            INDEX (`STATUS`),
            INDEX (`DT_UPDATE`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_channels` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `DRIVER` VARCHAR(32) NOT NULL DEFAULT 'manual',
            `NAME` VARCHAR(255) NOT NULL DEFAULT '',
            `LOCALE` VARCHAR(16) NOT NULL DEFAULT '',
            `ENABLED` TINYINT(1) NOT NULL DEFAULT 1,
            `APPROVAL_MODE` VARCHAR(32) NOT NULL DEFAULT 'manual_place',
            `SETTINGS_JSON` MEDIUMTEXT NULL,
            `POLICY_OVERRIDE` MEDIUMTEXT NULL,
            `NUM` INT NOT NULL DEFAULT 0,
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `DT_UPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            INDEX (`DRIVER`, `ENABLED`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_hashtags` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `NAME` VARCHAR(128) NOT NULL DEFAULT '',
            `SLUG` VARCHAR(128) NOT NULL DEFAULT '',
            `NOTES` TEXT NULL,
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_social_hashtag_slug` (`SLUG`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_assets` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `TITLE` VARCHAR(255) NOT NULL DEFAULT '',
            `STORAGE_PATH` VARCHAR(512) NOT NULL DEFAULT '',
            `MIME` VARCHAR(128) NOT NULL DEFAULT '',
            `BYTES` INT UNSIGNED NOT NULL DEFAULT 0,
            `DURATION_SEC` INT UNSIGNED NOT NULL DEFAULT 0,
            `POSTER_MEDIA_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `META_JSON` TEXT NULL,
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_posts` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `MATERIAL_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `CHANNEL_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `LOCALE` VARCHAR(16) NOT NULL DEFAULT '',
            `FORMAT` VARCHAR(32) NOT NULL DEFAULT 'text',
            `TITLE` VARCHAR(255) NOT NULL DEFAULT '',
            `BODY` MEDIUMTEXT NULL,
            `HTML_BODY` MEDIUMTEXT NULL,
            `SEO_TITLE` VARCHAR(255) NOT NULL DEFAULT '',
            `SEO_DESCRIPTION` TEXT NULL,
            `SLUG` VARCHAR(255) NOT NULL DEFAULT '',
            `CONTENT_STATUS` VARCHAR(32) NOT NULL DEFAULT 'draft',
            `PUBLISH_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `TIMEZONE` VARCHAR(64) NOT NULL DEFAULT 'UTC',
            `REVISION` INT UNSIGNED NOT NULL DEFAULT 1,
            `APPROVED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `APPROVED_BY_TYPE` VARCHAR(32) NOT NULL DEFAULT '',
            `APPROVED_BY_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `CMS_PAGE_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `UTM_SOURCE` VARCHAR(64) NOT NULL DEFAULT '',
            `UTM_MEDIUM` VARCHAR(64) NOT NULL DEFAULT '',
            `UTM_CAMPAIGN` VARCHAR(128) NOT NULL DEFAULT '',
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `DT_UPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            INDEX (`MATERIAL_ID`),
            INDEX (`CHANNEL_ID`),
            INDEX (`CONTENT_STATUS`, `PUBLISH_AT`),
            INDEX (`LOCALE`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_post_hashtags` (
            `POST_ID` INT UNSIGNED NOT NULL,
            `HASHTAG_ID` INT UNSIGNED NOT NULL,
            PRIMARY KEY (`POST_ID`, `HASHTAG_ID`),
            INDEX (`HASHTAG_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_post_media` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `POST_ID` INT UNSIGNED NOT NULL,
            `ASSET_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `MEDIA_ATTACHMENT_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `CAPTION` TEXT NULL,
            `ALT` VARCHAR(512) NOT NULL DEFAULT '',
            `SORT` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            INDEX (`POST_ID`, `SORT`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_outbox` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `POST_ID` INT UNSIGNED NOT NULL,
            `CHANNEL_ID` INT UNSIGNED NOT NULL,
            `PUBLISH_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `DELIVERY_STATUS` VARCHAR(32) NOT NULL DEFAULT 'pending',
            `LOCKED_UNTIL` INT UNSIGNED NOT NULL DEFAULT 0,
            `LOCKED_BY` VARCHAR(64) NOT NULL DEFAULT '',
            `ATTEMPT` INT UNSIGNED NOT NULL DEFAULT 0,
            `NEXT_ATTEMPT_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `LAST_ERROR` VARCHAR(512) NOT NULL DEFAULT '',
            `EXTERNAL_ID` VARCHAR(255) NOT NULL DEFAULT '',
            `EXTERNAL_IDS_JSON` TEXT NULL,
            `EXTERNAL_URL` VARCHAR(512) NOT NULL DEFAULT '',
            `PAYLOAD_REVISION` INT UNSIGNED NOT NULL DEFAULT 0,
            `PAYLOAD_SNAPSHOT_JSON` MEDIUMTEXT NULL,
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `DT_UPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            INDEX (`DELIVERY_STATUS`, `PUBLISH_AT`, `NEXT_ATTEMPT_AT`),
            INDEX (`POST_ID`),
            INDEX (`CHANNEL_ID`),
            INDEX (`LOCKED_UNTIL`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_policy` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `AUDIENCE` TEXT NULL,
            `TOPICS` TEXT NULL,
            `TONE` TEXT NULL,
            `ALLOW_PHRASES` TEXT NULL,
            `DENY_PHRASES` TEXT NULL,
            `CONTENT_LIMITS` TEXT NULL,
            `LENGTH_HINTS` TEXT NULL,
            `LINK_HASHTAG_CTA` TEXT NULL,
            `DT_UPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_journal` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `DT` INT UNSIGNED NOT NULL DEFAULT 0,
            `ACTOR_TYPE` VARCHAR(32) NOT NULL DEFAULT 'user',
            `ACTOR_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `ACTION` VARCHAR(64) NOT NULL DEFAULT '',
            `ENTITY_TYPE` VARCHAR(32) NOT NULL DEFAULT '',
            `ENTITY_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `DETAIL_JSON` MEDIUMTEXT NULL,
            PRIMARY KEY (`ID`),
            INDEX (`DT`),
            INDEX (`ENTITY_TYPE`, `ENTITY_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_metrics` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `OUTBOX_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `EXTERNAL_ID` VARCHAR(255) NOT NULL DEFAULT '',
            `METRIC` VARCHAR(64) NOT NULL DEFAULT '',
            `VALUE_NUM` DECIMAL(18,4) NOT NULL DEFAULT 0,
            `DT_SNAPSHOT` INT UNSIGNED NOT NULL DEFAULT 0,
            `META_JSON` TEXT NULL,
            PRIMARY KEY (`ID`),
            INDEX (`OUTBOX_ID`, `METRIC`, `DT_SNAPSHOT`),
            INDEX (`EXTERNAL_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    Database::clearSchemaCache();
};
