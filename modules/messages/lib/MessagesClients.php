<?php
declare(strict_types=1);

/** Link personal message contacts to CRM clients. History stays in the inbox. */
final class MessagesClients
{
    public static function ready(): bool
    {
        return ModuleManager::isEnabled('clients')
            && class_exists('ClientsRepository', false)
            && class_exists('ClientChannelsRepository', false)
            && class_exists('ClientIdentity', false);
    }

    public static function canCreate(): bool
    {
        return self::ready() && Auth::can('clients.edit');
    }

    /**
     * @return array{linked:int,created:int,skipped:int}
     */
    public static function auto(int $userId): array
    {
        self::assertReady();
        $linked = 0;
        $created = 0;
        $skipped = 0;
        foreach (MessagesContacts::list($userId) as $contact) {
            $contactId = (int)$contact['ID'];
            if ((int)($contact['CLIENT_ID'] ?? 0) > 0 || !self::hasDirect($userId, $contactId)) {
                continue;
            }
            $match = self::matchClient($userId, $contact);
            try {
                if ($match > 0) {
                    MessagesContacts::linkClient($userId, $contactId, $match);
                    self::rememberChannels($match, $userId, $contact);
                    $linked++;
                    continue;
                }
                if ($match < 0 || !self::canCreate() || !self::canOpenClient($userId, $contact)) {
                    $skipped++;
                    continue;
                }
                self::createAndLink($userId, $contactId);
                $created++;
            } catch (Throwable $e) {
                $skipped++;
            }
        }
        return ['linked' => $linked, 'created' => $created, 'skipped' => $skipped];
    }

    public static function createAndLink(int $userId, int $contactId): int
    {
        self::assertReady();
        $contact = MessagesOwner::requireOwned(MessagesContacts::find($userId, $contactId));
        if ((int)($contact['CLIENT_ID'] ?? 0) > 0) {
            return (int)$contact['CLIENT_ID'];
        }
        $match = self::matchClient($userId, $contact);
        if ($match > 0) {
            MessagesContacts::linkClient($userId, $contactId, $match);
            self::rememberChannels($match, $userId, $contact);
            return $match;
        }
        if ($match < 0) {
            throw new RuntimeException(t('messages.err.client_ambiguous'));
        }
        if (!self::canCreate()) {
            throw new RuntimeException(t('messages.err.clients_edit'));
        }
        if (!self::canOpenClient($userId, $contact)) {
            throw new RuntimeException(t('messages.err.client_need_channel'));
        }
        $phone = MessagesContacts::digits((string)($contact['PHONE'] ?? ''));
        $mail = MessagesContacts::email((string)($contact['EMAIL'] ?? ''));
        $name = trim((string)($contact['NAME'] ?? ''));
        if ($name === '') {
            $name = $phone !== '' ? $phone : $mail;
        }
        $clientId = ClientsRepository::create([
            'name' => mb_substr($name, 0, 190, 'UTF-8'),
            'tel' => $phone,
            'mail' => $mail,
            'birthday' => null,
            'gender' => null,
            'enabled' => 1,
            'status_id' => 0,
            'staff_user_id' => null,
            'surname' => null,
            'pname' => null,
            'patronymic' => null,
            'passport_serie' => null,
            'passport_number' => null,
            'passport_issued_by' => null,
            'passport_issued_at' => null,
            'passport_birthday' => null,
            'address_passport' => null,
            'address_fact' => null,
            'subscribe' => 0,
            'notes' => null,
            'password' => '',
        ]);
        self::rememberChannels($clientId, $userId, $contact);
        if (ClientsRepository::find($clientId) === null) {
            throw new RuntimeException(t('messages.err.client'));
        }
        Database::pdo()->prepare('UPDATE base_messages_contacts SET CLIENT_ID = ? WHERE ID = ? AND USER_ID = ?')
            ->execute([$clientId, $contactId, $userId]);
        return $clientId;
    }

    private static function assertReady(): void
    {
        if (!self::ready()) {
            throw new RuntimeException(t('messages.err.clients_off'));
        }
    }

    /**
     * @param array<string,mixed> $contact
     */
    private static function canOpenClient(int $userId, array $contact): bool
    {
        if (MessagesContacts::digits((string)($contact['PHONE'] ?? '')) !== '') {
            return true;
        }
        if (MessagesContacts::email((string)($contact['EMAIL'] ?? '')) !== '') {
            return true;
        }
        return self::channelRows($userId, $contact) !== [];
    }

    private static function hasDirect(int $userId, int $contactId): bool
    {
        foreach (MessagesContacts::links($userId, $contactId) as $link) {
            if ((string)($link['KIND'] ?? '') === 'direct') {
                return true;
            }
        }
        return false;
    }

    /**
     * Unique client id, 0 when none, -1 when several clients match.
     *
     * @param array<string,mixed> $contact
     */
    private static function matchClient(int $userId, array $contact): int
    {
        $ids = [];
        foreach (self::channelRows($userId, $contact) as $row) {
            foreach (ClientIdentity::findIdsByChannel((string)$row['type'], (string)$row['value']) as $id) {
                if ($id > 0 && ClientsRepository::canAccessClient($id)) {
                    $ids[$id] = $id;
                }
            }
        }
        $phone = MessagesContacts::digits((string)($contact['PHONE'] ?? ''));
        if ($phone !== '') {
            $byPhone = ClientsRepository::findByPhoneDigits($phone);
            $id = is_array($byPhone) ? (int)($byPhone['id'] ?? $byPhone['ID'] ?? 0) : 0;
            if ($id > 0 && ClientsRepository::canAccessClient($id)) {
                $ids[$id] = $id;
            }
            foreach (ClientIdentity::findIdsByChannel('phone', $phone) as $id) {
                if ($id > 0 && ClientsRepository::canAccessClient($id)) {
                    $ids[$id] = $id;
                }
            }
        }
        $mail = MessagesContacts::email((string)($contact['EMAIL'] ?? ''));
        if ($mail !== '' && Database::tableExists('base_clients')) {
            $st = Database::pdo()->prepare('SELECT id FROM base_clients WHERE mail = ? AND enabled = 1');
            $st->execute([$mail]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $id = (int)$id;
                if ($id > 0 && ClientsRepository::canAccessClient($id)) {
                    $ids[$id] = $id;
                }
            }
        }
        if (count($ids) > 1) {
            return -1;
        }
        return $ids === [] ? 0 : (int)array_values($ids)[0];
    }

    /**
     * @param array<string,mixed> $contact
     */
    private static function rememberChannels(int $clientId, int $userId, array $contact): void
    {
        $rows = self::channelRows($userId, $contact);
        $phone = MessagesContacts::digits((string)($contact['PHONE'] ?? ''));
        if ($phone !== '') {
            $rows[] = [
                'type' => 'phone',
                'value' => $phone,
                'value_norm' => ClientChannelsRepository::normalize('phone', $phone),
                'label' => '',
                'is_primary' => 0,
            ];
        }
        $mail = MessagesContacts::email((string)($contact['EMAIL'] ?? ''));
        if ($mail !== '') {
            $rows[] = [
                'type' => 'email',
                'value' => $mail,
                'value_norm' => ClientChannelsRepository::normalize('email', $mail),
                'label' => '',
                'is_primary' => 0,
            ];
        }
        $rows = ClientChannelsRepository::parse($rows);
        if ($rows !== []) {
            ClientChannelsRepository::merge($clientId, $rows);
        }
    }

    /**
     * @param array<string,mixed> $contact
     * @return list<array{type:string,value:string,value_norm:string,label:string,is_primary:int}>
     */
    private static function channelRows(int $userId, array $contact): array
    {
        $out = [];
        foreach (MessagesContacts::links($userId, (int)$contact['ID']) as $link) {
            $type = self::channelType((string)($link['PROVIDER'] ?? ''));
            if ($type === '') {
                continue;
            }
            $chatId = (int)($link['CHAT_ID'] ?? 0);
            $chat = $chatId > 0 ? MessagesRepository::chat($userId, $chatId) : null;
            $values = [trim((string)($link['PEER_EXT'] ?? ''))];
            if (is_array($chat)) {
                $values[] = trim((string)($chat['EXT_ID'] ?? ''));
            }
            foreach ($values as $value) {
                if ($value === '') {
                    continue;
                }
                $norm = ClientChannelsRepository::normalize($type, $value);
                if ($norm === '') {
                    continue;
                }
                $out[] = [
                    'type' => $type,
                    'value' => $value,
                    'value_norm' => $norm,
                    'label' => '',
                    'is_primary' => 0,
                ];
            }
        }
        return ClientChannelsRepository::parse($out);
    }

    private static function channelType(string $provider): string
    {
        return [
            'max' => 'max',
            'telegram' => 'telegram',
            'whatsapp' => 'whatsapp',
            'instagram' => 'instagram',
        ][$provider] ?? '';
    }
}
