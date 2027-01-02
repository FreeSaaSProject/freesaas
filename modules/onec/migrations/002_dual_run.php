<?php
declare(strict_types=1);

/** Dual-run: pull/push flags, appointment SoT, HTTP credentials for writable plugins, outbox. */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_onec_connections')) {
        return;
    }
    $alters = [
        'PULL_ENABLED' => "ALTER TABLE base_onec_connections ADD COLUMN PULL_ENABLED TINYINT UNSIGNED NOT NULL DEFAULT 1",
        'PUSH_ENABLED' => "ALTER TABLE base_onec_connections ADD COLUMN PUSH_ENABLED TINYINT UNSIGNED NOT NULL DEFAULT 0",
        'APPOINTMENT_SOT' => "ALTER TABLE base_onec_connections ADD COLUMN APPOINTMENT_SOT VARCHAR(16) NOT NULL DEFAULT 'onec'",
        'CLINIC_ID' => "ALTER TABLE base_onec_connections ADD COLUMN CLINIC_ID VARCHAR(64) NOT NULL DEFAULT ''",
        'HTTP_BASE' => "ALTER TABLE base_onec_connections ADD COLUMN HTTP_BASE VARCHAR(500) NOT NULL DEFAULT ''",
        'API_TOKEN' => 'ALTER TABLE base_onec_connections ADD COLUMN API_TOKEN TEXT NULL',
    ];
    foreach ($alters as $col => $sql) {
        if (!Database::columnExists('base_onec_connections', $col)) {
            $pdo->exec($sql);
        }
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_onec_outbox (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ID_CONNECTION INT UNSIGNED NOT NULL DEFAULT 0,
            ENTITY VARCHAR(32) NOT NULL DEFAULT '',
            LOCAL_ID INT UNSIGNED NOT NULL DEFAULT 0,
            OP VARCHAR(16) NOT NULL DEFAULT 'upsert',
            PAYLOAD_JSON TEXT NULL,
            STATUS VARCHAR(16) NOT NULL DEFAULT 'pending',
            ATTEMPTS SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            LAST_ERROR VARCHAR(96) NOT NULL DEFAULT '',
            DT_CREATE INT UNSIGNED NOT NULL DEFAULT 0,
            DT_UPDATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            KEY idx_onec_outbox_conn (ID_CONNECTION, STATUS, ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
