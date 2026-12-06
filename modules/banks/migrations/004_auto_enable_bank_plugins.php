<?php
declare(strict_types=1);

/**
 * Enable bank plugins that already have connections or credentials.
 *
 * @return callable(PDO):void
 */
return static function (PDO $pdo): void {
    $oauth = [
        'tochka' => 'banks_tochka',
        'alfa_ul' => 'banks_alfa_ul',
        'alfa_fl' => 'banks_alfa_fl',
        'tbank_ul' => 'banks_tbank_ul',
        'tbank_fl' => 'banks_tbank_fl',
        'sber_ul' => 'banks_sber_ul',
        'sber_fl' => 'banks_sber_fl',
    ];
    $file = [
        '1c_client_bank' => 'banks_1c_file',
        'card_csv' => 'banks_card_csv',
        'bank_csv' => 'banks_csv',
        'psb_card' => 'banks_card_csv',
        'tochka_csv' => 'banks_csv',
    ];

    $enable = static function (string $moduleId): void {
        if ($moduleId === '' || !is_dir(base_path('modules/' . $moduleId))) {
            return;
        }
        if (class_exists('ModuleManager', false) && ModuleManager::isEnabled($moduleId)) {
            return;
        }
        Config::setModuleEnabled($moduleId, true);
    };

    $seen = [];
    if (Database::tableExists('base_bank_connections')) {
        $rows = $pdo->query('SELECT DISTINCT PROVIDER FROM base_bank_connections')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($rows as $prov) {
            $p = strtolower(trim((string)$prov));
            $mod = $oauth[$p] ?? $file[$p] ?? null;
            if ($mod !== null) {
                $seen[$mod] = true;
            }
        }
    }

    $credHints = [
        'banks_tochka' => ['tochka_client_id', 'tochka_sandbox'],
        'banks_alfa_ul' => ['alfa_ul_client_id', 'alfa_ul_api_key', 'alfa_ul_sandbox'],
        'banks_alfa_fl' => ['alfa_fl_client_id'],
        'banks_tbank_ul' => ['tbank_ul_client_id', 'tbank_ul_access_token'],
        'banks_tbank_fl' => ['tbank_fl_client_id'],
        'banks_sber_ul' => ['sber_ul_client_id'],
        'banks_sber_fl' => ['sber_fl_client_id'],
    ];
    foreach ($credHints as $mod => $keys) {
        foreach ($keys as $key) {
            $val = trim((string)Config::get('banks', $key, ''));
            if ($val !== '' && $val !== '0' && $val !== 'CHANGE_ME') {
                $seen[$mod] = true;
                break;
            }
        }
    }

    if (class_exists('ModuleManager', false) && ModuleManager::isEnabled('banks')) {
        $seen['banks_1c_file'] = true;
        $seen['banks_card_csv'] = true;
        $seen['banks_csv'] = true;
    }

    foreach (array_keys($seen) as $mod) {
        $enable($mod);
    }
};
