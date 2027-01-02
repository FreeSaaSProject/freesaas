<?php
declare(strict_types=1);

/**
 * News schema moved to modules/news. Already-applied on existing DBs.
 * Fresh installs create these tables when the news module is enabled.
 */
return static function (PDO $pdo): void {
};
