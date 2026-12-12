<?php
declare(strict_types=1);

/**
 * Visitor code from workload nameanonim («Посетитель 000981540») + map.visitor_code
 * for bracelet-guest → ticket ID1C glue (alongside CLIENT_PHONE).
 */
return static function (PDO $pdo): void {
    $hasCol = static function (string $table, string $col) use ($pdo): bool {
        $st = $pdo->prepare(
            'SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $st->execute([$table, $col]);
        return (bool)$st->fetchColumn();
    };

    $after = $hasCol('base_fullstats', 'CLIENT_PHONE') ? 'CLIENT_PHONE' : 'ID1C_USER';
    if (!$hasCol('base_fullstats', 'CLIENT_NAMEANONIM')) {
        $pdo->exec(
            'ALTER TABLE base_fullstats
             ADD COLUMN CLIENT_NAMEANONIM VARCHAR(120) NOT NULL DEFAULT \'\' AFTER ' . $after
        );
    }
    if (!$hasCol('base_fullstats', 'CLIENT_VISITOR_CODE')) {
        $afterAnon = $hasCol('base_fullstats', 'CLIENT_NAMEANONIM') ? 'CLIENT_NAMEANONIM' : $after;
        $pdo->exec(
            'ALTER TABLE base_fullstats
             ADD COLUMN CLIENT_VISITOR_CODE VARCHAR(32) NOT NULL DEFAULT \'\' AFTER ' . $afterAnon . ',
             ADD KEY idx_client_visitor_code (CLIENT_VISITOR_CODE)'
        );
    }
    if ($hasCol('base_client_onec_map', 'onec_id') && !$hasCol('base_client_onec_map', 'visitor_code')) {
        $pdo->exec(
            'ALTER TABLE base_client_onec_map
             ADD COLUMN visitor_code VARCHAR(32) NOT NULL DEFAULT \'\' AFTER source,
             ADD KEY idx_visitor_code (visitor_code)'
        );
    }
};
