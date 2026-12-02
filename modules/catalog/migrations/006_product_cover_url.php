<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    if (!Database::tableExists('base_products')) {
        return;
    }
    if (!Database::columnExists('base_products', 'COVER_URL')) {
        $pdo->exec(
            'ALTER TABLE `base_products`
             ADD COLUMN `COVER_URL` VARCHAR(512) NOT NULL DEFAULT \'\' AFTER `description`'
        );
    }
};
