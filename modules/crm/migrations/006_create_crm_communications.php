<?php
declare(strict_types=1);

/**
 * Communication log per company / deal / contact (mail, phone, messengers, meetings).
 * dedupe_key (unique, nullable) makes agent retries idempotent: a repeated log call returns the first row.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_crm_communications (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            company_id INT UNSIGNED NOT NULL DEFAULT 0,
            deal_id INT UNSIGNED NOT NULL DEFAULT 0,
            client_id INT UNSIGNED NOT NULL DEFAULT 0,
            channel VARCHAR(16) NOT NULL DEFAULT 'other',
            direction VARCHAR(8) NOT NULL DEFAULT 'out',
            external_id VARCHAR(191) NOT NULL DEFAULT '',
            subject VARCHAR(255) NOT NULL DEFAULT '',
            summary TEXT NULL,
            body MEDIUMTEXT NULL,
            agreements TEXT NULL,
            objections TEXT NULL,
            refusal_reason VARCHAR(255) NOT NULL DEFAULT '',
            next_action_at INT UNSIGNED NOT NULL DEFAULT 0,
            opt_out TINYINT(1) NOT NULL DEFAULT 0,
            dedupe_key VARCHAR(191) NULL,
            author_user_id INT UNSIGNED NOT NULL DEFAULT 0,
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_crm_comm_dedupe (dedupe_key),
            KEY idx_crm_comm_deal (deal_id, created_at),
            KEY idx_crm_comm_company (company_id, created_at),
            KEY idx_crm_comm_client (client_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
