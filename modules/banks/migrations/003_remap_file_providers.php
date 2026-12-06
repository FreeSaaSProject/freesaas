<?php
declare(strict_types=1);

/**
 * @return callable(PDO):void
 */
return static function (PDO $pdo): void {
    $map = [
        'psb_card' => 'card_csv',
        'tochka_csv' => 'bank_csv',
    ];
    foreach ($map as $from => $to) {
        if (Database::tableExists('base_bank_connections')) {
            $pdo->prepare('UPDATE base_bank_connections SET PROVIDER = ? WHERE PROVIDER = ?')
                ->execute([$to, $from]);
        }
        if (Database::tableExists('base_bank_tx_map')) {
            $pdo->prepare('UPDATE base_bank_tx_map SET PROVIDER = ? WHERE PROVIDER = ?')
                ->execute([$to, $from]);
        }
    }
};
