<?php
declare(strict_types=1);

/** Personal message hub. Every row belongs to USER_ID; superadmin does not bypass ownership. */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_accounts` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `PROVIDER` VARCHAR(32) NOT NULL DEFAULT '',
            `EXT_ID` VARCHAR(128) NOT NULL DEFAULT '',
            `TITLE` VARCHAR(190) NOT NULL DEFAULT '',
            `STATUS` VARCHAR(32) NOT NULL DEFAULT 'new',
            `CAPS_JSON` TEXT NULL,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_owner_provider_ext` (`USER_ID`, `PROVIDER`, `EXT_ID`),
            KEY `idx_user` (`USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_chats` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `ACCOUNT_ID` INT UNSIGNED NOT NULL,
            `EXT_ID` VARCHAR(128) NOT NULL DEFAULT '',
            `KIND` VARCHAR(16) NOT NULL DEFAULT 'direct',
            `TITLE` VARCHAR(190) NOT NULL DEFAULT '',
            `CAPS_JSON` TEXT NULL,
            `UNREAD` INT UNSIGNED NOT NULL DEFAULT 0,
            `LAST_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `LAST_PREVIEW` VARCHAR(255) NOT NULL DEFAULT '',
            `HISTORY_FROM` INT UNSIGNED NOT NULL DEFAULT 0,
            `HISTORY_TO` INT UNSIGNED NOT NULL DEFAULT 0,
            `HISTORY_GAP` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `CONTACT_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_account_ext` (`ACCOUNT_ID`, `EXT_ID`),
            KEY `idx_user_last` (`USER_ID`, `LAST_AT`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_participants` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `CHAT_ID` INT UNSIGNED NOT NULL,
            `EXT_ID` VARCHAR(128) NOT NULL DEFAULT '',
            `NAME` VARCHAR(190) NOT NULL DEFAULT '',
            `IS_SELF` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_chat_peer` (`CHAT_ID`, `EXT_ID`),
            KEY `idx_user` (`USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_items` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `ACCOUNT_ID` INT UNSIGNED NOT NULL,
            `CHAT_ID` INT UNSIGNED NOT NULL,
            `EXT_ID` VARCHAR(128) NOT NULL DEFAULT '',
            `SENDER_EXT` VARCHAR(128) NOT NULL DEFAULT '',
            `SENDER_NAME` VARCHAR(190) NOT NULL DEFAULT '',
            `DIRECTION` VARCHAR(8) NOT NULL DEFAULT 'in',
            `TEXT` TEXT NULL,
            `SENT_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `REPLY_TO` VARCHAR(128) NOT NULL DEFAULT '',
            `EDITED` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `DELETED` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `CLIENT_CID` VARCHAR(64) NOT NULL DEFAULT '',
            `IMPORT_BATCH` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_account_chat_ext` (`ACCOUNT_ID`, `CHAT_ID`, `EXT_ID`),
            KEY `idx_chat_sent` (`CHAT_ID`, `SENT_AT`, `ID`),
            KEY `idx_user` (`USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_reactions` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `MESSAGE_ID` INT UNSIGNED NOT NULL,
            `ACTOR_EXT` VARCHAR(128) NOT NULL DEFAULT '',
            `EMOJI` VARCHAR(32) NOT NULL DEFAULT '',
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_msg_actor_emoji` (`MESSAGE_ID`, `ACTOR_EXT`, `EMOJI`),
            KEY `idx_user` (`USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_attachments` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `MESSAGE_ID` INT UNSIGNED NOT NULL,
            `KIND` VARCHAR(32) NOT NULL DEFAULT 'file',
            `NAME` VARCHAR(190) NOT NULL DEFAULT '',
            `MIME` VARCHAR(120) NOT NULL DEFAULT '',
            `SIZE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            KEY `idx_message` (`MESSAGE_ID`),
            KEY `idx_user` (`USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_contacts` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `NAME` VARCHAR(190) NOT NULL DEFAULT '',
            `CLIENT_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `NOTE` VARCHAR(255) NOT NULL DEFAULT '',
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            KEY `idx_user_name` (`USER_ID`, `NAME`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_contact_links` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `CONTACT_ID` INT UNSIGNED NOT NULL,
            `ACCOUNT_ID` INT UNSIGNED NOT NULL,
            `PEER_EXT` VARCHAR(128) NOT NULL DEFAULT '',
            `CHAT_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_owner_account_peer` (`USER_ID`, `ACCOUNT_ID`, `PEER_EXT`),
            KEY `idx_contact` (`CONTACT_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_groups` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `NAME` VARCHAR(190) NOT NULL DEFAULT '',
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            KEY `idx_user` (`USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_group_members` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `GROUP_ID` INT UNSIGNED NOT NULL,
            `CONTACT_ID` INT UNSIGNED NOT NULL,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_group_contact` (`GROUP_ID`, `CONTACT_ID`),
            KEY `idx_user` (`USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_devices` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `ACCOUNT_ID` INT UNSIGNED NOT NULL,
            `DEVICE_ID` VARCHAR(64) NOT NULL DEFAULT '',
            `LABEL` VARCHAR(120) NOT NULL DEFAULT '',
            `TOKEN_PREFIX` VARCHAR(16) NOT NULL DEFAULT '',
            `TOKEN_HASH` CHAR(64) NOT NULL DEFAULT '',
            `ENABLED` TINYINT UNSIGNED NOT NULL DEFAULT 1,
            `LAST_SEEN_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `REVOKED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_token` (`TOKEN_HASH`),
            KEY `idx_user` (`USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_outbox` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `ACCOUNT_ID` INT UNSIGNED NOT NULL,
            `CHAT_ID` INT UNSIGNED NOT NULL,
            `OP_ID` VARCHAR(64) NOT NULL DEFAULT '',
            `TEXT` TEXT NULL,
            `REPLY_TO` VARCHAR(128) NOT NULL DEFAULT '',
            `STATUS` TINYINT UNSIGNED NOT NULL DEFAULT 1,
            `LEASE_UNTIL` INT UNSIGNED NOT NULL DEFAULT 0,
            `LEASE_DEVICE` INT UNSIGNED NOT NULL DEFAULT 0,
            `PROVIDER_MSG_ID` VARCHAR(128) NOT NULL DEFAULT '',
            `ERROR` VARCHAR(255) NOT NULL DEFAULT '',
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_op` (`OP_ID`),
            KEY `idx_account_status` (`ACCOUNT_ID`, `STATUS`, `LEASE_UNTIL`),
            KEY `idx_user` (`USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_sync` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `ACCOUNT_ID` INT UNSIGNED NOT NULL,
            `CHAT_EXT` VARCHAR(128) NOT NULL DEFAULT '',
            `CURSOR` VARCHAR(190) NOT NULL DEFAULT '',
            `PHASE` VARCHAR(32) NOT NULL DEFAULT 'recent',
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_account_chat` (`ACCOUNT_ID`, `CHAT_EXT`),
            KEY `idx_user` (`USER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_drafts` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `USER_ID` INT UNSIGNED NOT NULL,
            `CHAT_ID` INT UNSIGNED NOT NULL,
            `TEXT` TEXT NULL,
            `REPLY_TO` VARCHAR(128) NOT NULL DEFAULT '',
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_user_chat` (`USER_ID`, `CHAT_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    Database::clearSchemaCache();
};
