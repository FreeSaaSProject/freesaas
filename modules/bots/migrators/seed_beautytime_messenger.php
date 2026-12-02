<?php
declare(strict_types=1);

/**
 * Idempotent test seed: company «Космеология Бьютайм», client Надежда Клешнина,
 * Max dedicated bot @se15234958_bot with placeholder token.
 *
 * @return array{ok:bool,message:string,client_id?:int,company_id?:int,bot?:string,stats?:array}
 */
return static function (): array {
    require_once base_path('modules/bots/lib/BotRegistry.php');
    require_once base_path('modules/bots/lib/ClientMessengerHandoff.php');
    if (is_file(base_path('modules/clients/lib/ClientsRepository.php'))) {
        require_once base_path('modules/clients/lib/ClientsRepository.php');
    }
    if (is_file(base_path('modules/clients/lib/ClientChannelsRepository.php'))) {
        require_once base_path('modules/clients/lib/ClientChannelsRepository.php');
    }
    if (is_file(base_path('modules/clients/lib/ClientIdentity.php'))) {
        require_once base_path('modules/clients/lib/ClientIdentity.php');
    }

    $tel = ClientIdentity::normalizePhone('9370757595');
    $mail = ClientIdentity::normalizeEmail('badbaeva@mail.ru');
    $name = 'Надежда Клешнина';
    $companyName = 'Космеология Бьютайм';
    $noteTag = '[messenger-test] ' . $companyName;

    $clientId = 0;
    if (class_exists('ClientsRepository', false) && Database::tableExists('base_clients')) {
        $ids = ClientIdentity::findIdsByPhone($tel);
        if ($ids === [] && $mail !== '') {
            $ids = ClientIdentity::findIdsByEmail($mail);
        }
        if ($ids !== []) {
            $clientId = $ids[0];
            $row = ClientsRepository::find($clientId) ?: [];
            $notes = trim((string)($row['notes'] ?? ''));
            if (strpos($notes, '[messenger-test]') === false) {
                $notes = trim($notes . "\n" . $noteTag);
            }
            ClientsRepository::update($clientId, [
                'name' => $name,
                'tel' => $tel !== '' ? $tel : (string)($row['tel'] ?? ''),
                'mail' => $mail !== '' ? $mail : (string)($row['mail'] ?? ''),
                'birthday' => (string)($row['birthday'] ?? ''),
                'gender' => $row['gender'] ?? null,
                'enabled' => '1',
                'status_id' => (int)($row['status_id'] ?? 0),
                'staff_user_id' => (int)($row['staff_user_id'] ?? 0),
                'surname' => (string)($row['surname'] ?? 'Клешнина'),
                'pname' => (string)($row['pname'] ?? 'Надежда'),
                'patronymic' => (string)($row['patronymic'] ?? ''),
                'passport_serie' => (string)($row['passport_serie'] ?? ''),
                'passport_number' => (string)($row['passport_number'] ?? ''),
                'passport_issued_by' => (string)($row['passport_issued_by'] ?? ''),
                'passport_issued_at' => (string)($row['passport_issued_at'] ?? ''),
                'passport_birthday' => (string)($row['passport_birthday'] ?? ''),
                'address_passport' => (string)($row['address_passport'] ?? ''),
                'address_fact' => (string)($row['address_fact'] ?? ''),
                'subscribe' => (int)($row['subscribe'] ?? 0),
                'notes' => $notes,
            ]);
        } else {
            $statusId = 0;
            if (Database::tableExists('base_client_statuses')) {
                $statusId = (int)Database::pdo()->query(
                    'SELECT id FROM base_client_statuses ORDER BY id ASC LIMIT 1'
                )->fetchColumn();
            }
            $clientId = ClientsRepository::create([
                'name' => $name,
                'tel' => $tel,
                'mail' => $mail,
                'password' => '',
                'birthday' => '',
                'gender' => null,
                'enabled' => '1',
                'status_id' => $statusId,
                'staff_user_id' => 0,
                'surname' => 'Клешнина',
                'pname' => 'Надежда',
                'patronymic' => '',
                'passport_serie' => '',
                'passport_number' => '',
                'passport_issued_by' => '',
                'passport_issued_at' => '',
                'passport_birthday' => '',
                'address_passport' => '',
                'address_fact' => '',
                'subscribe' => 0,
                'notes' => $noteTag,
            ]);
        }
        if ($clientId > 0 && class_exists('ClientChannelsRepository', false)) {
            ClientChannelsRepository::merge($clientId, [
                [
                    'type' => 'phone',
                    'value' => '+' . $tel,
                    'value_norm' => $tel,
                    'label' => '',
                    'is_primary' => 1,
                ],
                [
                    'type' => 'email',
                    'value' => $mail,
                    'value_norm' => $mail,
                    'label' => '',
                    'is_primary' => 0,
                ],
            ]);
        }
    }

    $companyId = 0;
    if ($clientId > 0 && ModuleManager::isEnabled('crm') && Database::tableExists('base_crm_companies')) {
        require_once base_path('modules/crm/lib/CrmCompaniesRepository.php');
        $st = Database::pdo()->prepare('SELECT id FROM base_crm_companies WHERE name = ? LIMIT 1');
        $st->execute([$companyName]);
        $companyId = (int)$st->fetchColumn();
        if ($companyId < 1) {
            $companyId = CrmCompaniesRepository::create([
                'name' => $companyName,
                'notes' => $noteTag,
                'enabled' => 1,
                'phone' => '+' . $tel,
                'email' => $mail,
            ], [$clientId], $clientId);
        } else {
            CrmCompaniesRepository::update($companyId, [
                'name' => $companyName,
                'notes' => $noteTag,
                'enabled' => 1,
                'phone' => '+' . $tel,
                'email' => $mail,
                'inn' => '',
                'kpp' => '',
                'website' => '',
                'address' => '',
                'responsible_user_id' => 0,
            ], [$clientId], $clientId);
        }
    }

    $tokenNote = 'placeholder_set';
    $existing = BotRegistry::channel(ClientMessengerHandoff::BOT_CODE, 'max');
    if ($existing !== null && ($existing['token'] ?? '') !== ''
        && strpos((string)$existing['token'], 'PLACEHOLDER_') !== 0
    ) {
        BotRegistry::save(ClientMessengerHandoff::BOT_CODE, 'max', [
            'audience' => 'client',
            'title' => '@se15234958_bot',
            'purposes' => ClientMessengerHandoff::PURPOSE,
        ]);
        $tokenNote = 'token_kept';
    } else {
        $token = 'PLACEHOLDER_MAX_se15234958_' . bin2hex(random_bytes(8));
        $secret = bin2hex(random_bytes(32));
        BotRegistry::save(ClientMessengerHandoff::BOT_CODE, 'max', [
            'audience' => 'client',
            'title' => '@se15234958_bot',
            'token' => $token,
            'webhook_secret' => $secret,
            'purposes' => ClientMessengerHandoff::PURPOSE,
        ]);
    }

    return [
        'ok' => true,
        'message' => 'client=' . $clientId . ' company=' . $companyId . ' bot=se15234958/' . $tokenNote,
        'client_id' => $clientId,
        'company_id' => $companyId,
        'bot' => ClientMessengerHandoff::BOT_CODE,
        'stats' => [
            'ok' => true,
            'client_id' => $clientId,
            'company_id' => $companyId,
            'bot' => ClientMessengerHandoff::BOT_CODE,
            'token' => $tokenNote,
            'message' => 'client=' . $clientId . ' company=' . $companyId . ' bot=se15234958/' . $tokenNote,
        ],
    ];
};
