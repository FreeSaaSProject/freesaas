<?php
declare(strict_types=1);

/**
 * Second pass of the legacy cleanup of `base_users` (see 032): columns that held data but that no code of this
 * repository reads or writes. The owner decided the data is dead (old-admin badge counters, old contact/social
 * fields, plan counters, personal ids the staff card never showed), so they go unconditionally.
 *
 * `address` stays (the staff card uses it). Greenfield installs never had these columns: no-op; re-running is a no-op.
 * Do not add a column here while any code reads it — grep the repository first.
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_users')) {
        return;
    }
    $drop = [];
    foreach ([
        'more_tels', 'pubic_tels', 'passportID', 'ID_LAST_COMMENTS', 'kpi', 'CONFLICT', 'UNREAD',
        'month_current_value', 'DT_UPDATE_month_current_value', 'link_vk', 'link_fb', 'link_ig', 'IS_CONSULTER',
        'inn', 'passport',
    ] as $col) {
        if (Database::columnExists('base_users', $col)) {
            $drop[] = 'DROP COLUMN `' . $col . '`';
        }
    }
    if ($drop !== []) {
        $pdo->exec('ALTER TABLE `base_users` ' . implode(', ', $drop));
        Database::clearSchemaCache();
    }
};
