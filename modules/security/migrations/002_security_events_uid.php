<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $exists = $pdo->query("SHOW TABLES LIKE 'base_security_events'")->fetch();
    if (!$exists) {
        return;
    }
    $has = $pdo->query("SHOW COLUMNS FROM `base_security_events` LIKE 'uid'")->fetch();
    if (!$has) {
        $pdo->exec('ALTER TABLE `base_security_events` ADD COLUMN `uid` CHAR(32) NULL AFTER `id`');
    }
    $idx = $pdo->query("SHOW INDEX FROM `base_security_events` WHERE Key_name = 'uq_uid'")->fetch();
    if (!$idx) {
        $pdo->exec('ALTER TABLE `base_security_events` ADD UNIQUE KEY `uq_uid` (`uid`)');
    }
};
