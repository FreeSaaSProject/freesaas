<?php
declare(strict_types=1);

/** Drop repeated WhatsApp and Instagram lines left by an unstable scrape, and trim bubble chrome. */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_messages_items') || !Database::tableExists('base_messages_accounts')) {
        return;
    }
    if (!class_exists('MessagesIngest', false)) {
        require_once dirname(__DIR__) . '/lib/MessagesIngest.php';
    }
    $st = $pdo->query(
        "SELECT c.ID, c.USER_ID
         FROM base_messages_chats c
         INNER JOIN base_messages_accounts a ON a.ID = c.ACCOUNT_ID
         WHERE a.PROVIDER IN ('whatsapp', 'instagram')"
    );
    foreach ($st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $row) {
        MessagesIngest::collapseChat((int)$row['USER_ID'], (int)$row['ID']);
    }
};
