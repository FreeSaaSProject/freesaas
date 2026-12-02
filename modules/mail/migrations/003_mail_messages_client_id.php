<?php
declare(strict_types=1);

/** Link inbound IMAP messages to base_clients when identity resolves. */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_mail_messages')) {
        return;
    }
    if (!Database::columnExists('base_mail_messages', 'CLIENT_ID')) {
        $pdo->exec(
            'ALTER TABLE `base_mail_messages`
             ADD COLUMN `CLIENT_ID` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `EMPLOYEE_ID`,
             ADD INDEX `idx_mail_msg_client` (`CLIENT_ID`)'
        );
    }
    Database::clearSchemaCache();
};
