<?php
declare(strict_types=1);

/**
 * Public site registry: storefront vs external host, plus extra origins for embeds.
 * Existing rows stay storefront. External hosts are not served as CMS.
 *
 * @return callable(PDO):void
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_site_hosts')) {
        return;
    }
    if (!Database::columnExists('base_site_hosts', 'kind')) {
        $pdo->exec(
            "ALTER TABLE base_site_hosts
             ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT 'storefront' AFTER host"
        );
    }
    if (!Database::columnExists('base_site_hosts', 'origins')) {
        $pdo->exec(
            "ALTER TABLE base_site_hosts
             ADD COLUMN origins VARCHAR(1024) NOT NULL DEFAULT '' AFTER kind"
        );
    }
    $pdo->exec(
        "UPDATE base_site_hosts SET kind = 'storefront'
         WHERE kind = '' OR kind IS NULL OR kind NOT IN ('storefront', 'external')"
    );
    $pdo->exec(
        "UPDATE base_site_hosts SET is_default = 0 WHERE kind = 'external' AND is_default = 1"
    );
};
