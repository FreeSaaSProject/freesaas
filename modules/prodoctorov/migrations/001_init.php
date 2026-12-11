<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS base_prodoctorov_doctors (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            USER_ID INT UNSIGNED NOT NULL,
            BRANCH_ID INT UNSIGNED NOT NULL DEFAULT 0,
            EXTERNAL_ID VARCHAR(128) NOT NULL DEFAULT '',
            PROFILE_URL VARCHAR(512) NOT NULL DEFAULT '',
            BOOKING_ENABLED TINYINT(1) NOT NULL DEFAULT 0,
            SPECIALTY VARCHAR(191) NOT NULL DEFAULT '',
            PRIMARY_PRODUCT_ID INT UNSIGNED NOT NULL DEFAULT 0,
            AGE_MIN TINYINT UNSIGNED NOT NULL DEFAULT 0,
            AGE_MAX TINYINT UNSIGNED NOT NULL DEFAULT 99,
            RATING DECIMAL(3,2) NULL DEFAULT NULL,
            REVIEWS_COUNT INT UNSIGNED NOT NULL DEFAULT 0,
            SYNCED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_prodoctorov_doctor_user (USER_ID),
            KEY idx_prodoctorov_doctor_ext (EXTERNAL_ID),
            KEY idx_prodoctorov_doctor_booking (BOOKING_ENABLED)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS base_prodoctorov_services (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRODUCT_ID INT UNSIGNED NOT NULL,
            EXTERNAL_ID VARCHAR(128) NOT NULL DEFAULT '',
            BOOKING_ENABLED TINYINT(1) NOT NULL DEFAULT 0,
            SYNCED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_prodoctorov_service_product (PRODUCT_ID),
            KEY idx_prodoctorov_service_ext (EXTERNAL_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS base_prodoctorov_appointments (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            EXTERNAL_APPOINTMENT_ID VARCHAR(128) NOT NULL,
            ORDER_ID INT UNSIGNED NOT NULL DEFAULT 0,
            USER_ID INT UNSIGNED NOT NULL DEFAULT 0,
            CLIENT_ID INT UNSIGNED NOT NULL DEFAULT 0,
            STATUS VARCHAR(32) NOT NULL DEFAULT 'created',
            PAYLOAD_JSON MEDIUMTEXT NULL,
            CREATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            UPDATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_prodoctorov_appt_ext (EXTERNAL_APPOINTMENT_ID),
            KEY idx_prodoctorov_appt_order (ORDER_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS base_prodoctorov_sync_log (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ACTION VARCHAR(64) NOT NULL,
            STATUS VARCHAR(16) NOT NULL DEFAULT 'ok',
            DETAILS TEXT NULL,
            CREATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            KEY idx_prodoctorov_log_created (CREATED_AT)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
