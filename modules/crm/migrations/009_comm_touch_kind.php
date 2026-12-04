<?php
declare(strict_types=1);

/**
 * Distinguish initiative outreach vs replies so contact frequency limits
 * apply only to proactive touches, not to answers / journal of real traffic.
 */
return static function (PDO $pdo): void {
    $st = $pdo->query("SHOW COLUMNS FROM base_crm_communications LIKE 'touch_kind'");
    if ($st !== false && $st->fetch(PDO::FETCH_ASSOC)) {
        return;
    }
    $pdo->exec(
        "ALTER TABLE base_crm_communications
         ADD COLUMN touch_kind VARCHAR(16) NOT NULL DEFAULT 'initiative'
         AFTER direction"
    );
    $pdo->exec(
        'ALTER TABLE base_crm_communications
         ADD KEY idx_crm_comm_client_out (client_id, direction, touch_kind, created_at)'
    );
};
