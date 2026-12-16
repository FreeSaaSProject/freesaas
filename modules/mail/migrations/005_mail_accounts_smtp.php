<?php
declare(strict_types=1);

/**
 * Per-mailbox SMTP (outbound) + ACCOUNT_ID on the send queue.
 */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_mail_accounts')) {
        $cols = [
            'SMTP_HOST' => "ADD COLUMN `SMTP_HOST` VARCHAR(255) NOT NULL DEFAULT '' AFTER `IMAP_FOLDER`",
            'SMTP_PORT' => "ADD COLUMN `SMTP_PORT` SMALLINT UNSIGNED NOT NULL DEFAULT 587 AFTER `SMTP_HOST`",
            'SMTP_ENCRYPTION' => "ADD COLUMN `SMTP_ENCRYPTION` VARCHAR(8) NOT NULL DEFAULT 'tls' AFTER `SMTP_PORT`",
            'SMTP_USER' => "ADD COLUMN `SMTP_USER` VARCHAR(255) NOT NULL DEFAULT '' AFTER `SMTP_ENCRYPTION`",
            'SMTP_PASS' => "ADD COLUMN `SMTP_PASS` VARCHAR(512) NOT NULL DEFAULT '' AFTER `SMTP_USER`",
        ];
        foreach ($cols as $name => $ddl) {
            if (!Database::columnExists('base_mail_accounts', $name)) {
                $pdo->exec('ALTER TABLE `base_mail_accounts` ' . $ddl);
            }
        }
    }

    if (Database::tableExists('base_mail_sends')
        && !Database::columnExists('base_mail_sends', 'ACCOUNT_ID')
    ) {
        $pdo->exec(
            'ALTER TABLE `base_mail_sends`
             ADD COLUMN `ACCOUNT_ID` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `CLIENT_ID`,
             ADD INDEX `idx_mail_sends_account` (`ACCOUNT_ID`)'
        );
    }

    Database::clearSchemaCache();
};
