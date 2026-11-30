<?php
declare(strict_types=1);

/**
 * Working periods (ID_TYPE=3) are no longer used; only leave rows remain.
 * Irreversible — take a backup first.
 */
return static function (PDO $pdo): void {
    $pdo->exec('DELETE FROM base_vacations WHERE ID_TYPE = 3');
};
