<?php
declare(strict_types=1);

/**
 * Daily aggregates for privacy-first web analytics. No raw hits.
 *
 * @return callable(PDO):void
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_hosts (
            host_id INT UNSIGNED NOT NULL,
            site_key VARCHAR(32) NOT NULL,
            timezone VARCHAR(64) NOT NULL DEFAULT '',
            tracking_enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
            uniques_enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (host_id),
            UNIQUE KEY uq_site_key (site_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_goals (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            host_id INT UNSIGNED NOT NULL,
            name VARCHAR(64) NOT NULL,
            enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
            PRIMARY KEY (id),
            UNIQUE KEY uq_host_goal (host_id, name),
            KEY idx_host (host_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_host_acl (
            user_id INT UNSIGNED NOT NULL,
            host_id INT UNSIGNED NOT NULL,
            PRIMARY KEY (user_id, host_id),
            KEY idx_host (host_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_daily (
            host_id INT UNSIGNED NOT NULL,
            day DATE NOT NULL,
            pageviews INT UNSIGNED NOT NULL DEFAULT 0,
            events INT UNSIGNED NOT NULL DEFAULT 0,
            uniques INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (host_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_pages (
            host_id INT UNSIGNED NOT NULL,
            day DATE NOT NULL,
            path VARCHAR(255) NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (host_id, day, path),
            KEY idx_host_day (host_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_countries (
            host_id INT UNSIGNED NOT NULL,
            day DATE NOT NULL,
            country CHAR(2) NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (host_id, day, country),
            KEY idx_host_day (host_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_sources (
            host_id INT UNSIGNED NOT NULL,
            day DATE NOT NULL,
            channel VARCHAR(16) NOT NULL,
            referrer_host VARCHAR(255) NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (host_id, day, channel, referrer_host),
            KEY idx_host_day (host_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_utm (
            host_id INT UNSIGNED NOT NULL,
            day DATE NOT NULL,
            source VARCHAR(64) NOT NULL,
            medium VARCHAR(64) NOT NULL,
            campaign VARCHAR(64) NOT NULL,
            content VARCHAR(64) NOT NULL,
            term VARCHAR(64) NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (host_id, day, source, medium, campaign, content, term),
            KEY idx_host_day (host_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_tech (
            host_id INT UNSIGNED NOT NULL,
            day DATE NOT NULL,
            device VARCHAR(16) NOT NULL,
            browser VARCHAR(16) NOT NULL,
            os VARCHAR(16) NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (host_id, day, device, browser, os),
            KEY idx_host_day (host_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_events (
            host_id INT UNSIGNED NOT NULL,
            day DATE NOT NULL,
            goal VARCHAR(64) NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (host_id, day, goal),
            KEY idx_host_day (host_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_uniques (
            host_id INT UNSIGNED NOT NULL,
            day DATE NOT NULL,
            hll MEDIUMBLOB NOT NULL,
            PRIMARY KEY (host_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_webanalytics_salts (
            host_id INT UNSIGNED NOT NULL,
            day DATE NOT NULL,
            salt CHAR(64) NOT NULL,
            PRIMARY KEY (host_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
