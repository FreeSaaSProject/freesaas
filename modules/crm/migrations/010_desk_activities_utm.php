<?php
declare(strict_types=1);

/** Sales desk: deal activities + UTM attribution columns on deals. */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_crm_activities (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            deal_id INT UNSIGNED NOT NULL DEFAULT 0,
            kind VARCHAR(16) NOT NULL DEFAULT 'reminder',
            title VARCHAR(255) NOT NULL DEFAULT '',
            due_at INT UNSIGNED NOT NULL DEFAULT 0,
            responsible_user_id INT UNSIGNED NOT NULL DEFAULT 0,
            done_at INT UNSIGNED NOT NULL DEFAULT 0,
            created_by INT UNSIGNED NOT NULL DEFAULT 0,
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_crm_act_deal (deal_id, done_at, due_at),
            KEY idx_crm_act_due (done_at, due_at),
            KEY idx_crm_act_resp (responsible_user_id, done_at, due_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $cols = [
        'utm_source' => "VARCHAR(64) NOT NULL DEFAULT ''",
        'utm_medium' => "VARCHAR(64) NOT NULL DEFAULT ''",
        'utm_campaign' => "VARCHAR(128) NOT NULL DEFAULT ''",
        'amount_min_hint' => null, // skip — filter only
    ];
    foreach (['utm_source' => "VARCHAR(64) NOT NULL DEFAULT '' AFTER source",
              'utm_medium' => "VARCHAR(64) NOT NULL DEFAULT '' AFTER utm_source",
              'utm_campaign' => "VARCHAR(128) NOT NULL DEFAULT '' AFTER utm_medium"] as $name => $def) {
        $st = $pdo->query("SHOW COLUMNS FROM base_crm_deals LIKE " . $pdo->quote($name));
        if ($st && !$st->fetch(PDO::FETCH_ASSOC)) {
            $pdo->exec("ALTER TABLE base_crm_deals ADD COLUMN {$name} {$def}");
        }
    }
};
