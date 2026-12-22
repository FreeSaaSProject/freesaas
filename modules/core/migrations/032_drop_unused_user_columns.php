<?php
declare(strict_types=1);

/**
 * Retire columns of `base_users` that only the old admin (oper) ever used. The cutoff is done: nothing but
 * FreeSaaS reads this table, and no code of this repository references these columns.
 *
 * Safe by construction:
 * - a column is dropped only when it exists AND holds no data (NULL / '' / 0 in every row); a column with data is
 *   left alone, so nothing is lost silently (the director decides what to do with it);
 * - greenfield installs never had them: no-op;
 * - re-running is a no-op.
 * Do not add a column here while any code reads it — grep the repository first.
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_users')) {
        return;
    }
    $candidates = [
        'address2', 'more_tels', 'pubic_tels', 'passportID', 'followers', 'count_vacations',
        'news_good_id', 'news_bad_id', 'news_plans_id', 'ID_LAST_COMMENTS', 'kpi', 'CONFLICT', 'UNREAD',
        'month_plan', 'month_plan_sert', 'month_current_value', 'DT_UPDATE_month_current_value',
        'link_vk', 'link_fb', 'link_ig', 'TIME_KOEFF', 'SWITCH_LIMIT', 'SWITCH_LIMIT_2', 'IS_CONSULTER',
    ];
    $numeric = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real', 'bit', 'year'];
    $drop = [];
    foreach ($candidates as $col) {
        if (!Database::columnExists('base_users', $col)) {
            continue;
        }
        $st = $pdo->prepare(
            'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $st->execute(['base_users', $col]);
        $type = strtolower((string)$st->fetchColumn());
        $zero = in_array($type, $numeric, true) ? '0' : "''";
        $used = (int)$pdo->query("SELECT COUNT(*) FROM `base_users` WHERE `{$col}` IS NOT NULL AND `{$col}` <> {$zero}")->fetchColumn();
        if ($used === 0) {
            $drop[] = 'DROP COLUMN `' . $col . '`';
        }
    }
    if ($drop !== []) {
        $pdo->exec('ALTER TABLE `base_users` ' . implode(', ', $drop));
        Database::clearSchemaCache();
    }
};
