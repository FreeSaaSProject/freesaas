<?php
declare(strict_types=1);

/**
 * Find a person in stored dialogs and, when the channel can search, on the live account.
 * Opening a dialog stores the chat. It does not send a message.
 */
final class MessagesFind
{
    /**
     * @return list<array<string,mixed>>
     */
    public static function search(int $userId, string $query, array $queries = [], array $accountIds = []): array
    {
        $query = trim($query);
        $queries = MessagesSearch::mergeTyped(MessagesSearch::stringList($queries), $query);
        if ($queries === []) {
            return [];
        }
        $accountIds = MessagesSearch::intList($accountIds);
        $accounts = [];
        if ($accountIds === []) {
            $accounts = self::searchAccounts($userId, 0);
        } else {
            foreach ($accountIds as $accountId) {
                foreach (self::searchAccounts($userId, $accountId) as $account) {
                    $accounts[] = $account;
                }
            }
        }
        $people = [];
        $seen = [];
        foreach ($queries as $one) {
            $people = array_merge($people, self::searchLocal($userId, $one));
            $seen = self::seenKeys($people);
            foreach ($accounts as $account) {
                $people = array_merge($people, self::searchAccount($userId, $account, $one, $seen));
            }
        }
        return self::present($userId, self::filterAccounts($people, $accountIds));
    }

    /**
     * Group hits that look like one person and attach a saved contact when the match is unique.
     *
     * @param list<array<string,mixed>> $people
     * @return list<array<string,mixed>>
     */
    public static function present(int $userId, array $people, int $preferContactId = 0): array
    {
        $clusters = [];
        foreach ($people as $person) {
            $person = self::withChannelTitles($person);
            $placed = false;
            foreach ($clusters as &$cluster) {
                $samePhone = trim((string)($person['phone'] ?? '')) !== ''
                    && MessagesContacts::digits((string)$person['phone']) === MessagesContacts::digits((string)($cluster['phone'] ?? ''));
                $samePerson = self::directHit($person) && self::directHit($cluster)
                    && MessagesContacts::namesOverlap((string)$person['name'], (string)$cluster['name']);
                if ($samePhone || $samePerson) {
                    foreach (is_array($person['channels'] ?? null) ? $person['channels'] : [] as $channel) {
                        $cluster['channels'][] = $channel;
                    }
                    if (trim((string)($cluster['phone'] ?? '')) === '' && trim((string)($person['phone'] ?? '')) !== '') {
                        $cluster['phone'] = (string)$person['phone'];
                    }
                    if ((int)($cluster['contact_id'] ?? 0) < 1 && (int)($person['contact_id'] ?? 0) > 0) {
                        $cluster['contact_id'] = (int)$person['contact_id'];
                    }
                    if (!self::directHit($cluster) && self::directHit($person)) {
                        $cluster['name'] = (string)$person['name'];
                    }
                    $placed = true;
                    break;
                }
            }
            unset($cluster);
            if (!$placed) {
                $person['name'] = MessagesContacts::cleanTitle((string)($person['name'] ?? ''));
                $clusters[] = $person;
            }
        }
        foreach ($clusters as &$cluster) {
            $cluster['name'] = MessagesContacts::cleanTitle((string)($cluster['name'] ?? ''));
            $contactId = (int)($cluster['contact_id'] ?? 0);
            $contact = $contactId > 0 ? MessagesContacts::find($userId, $contactId) : null;
            if ($contact === null && self::directHit($cluster)) {
                $contact = MessagesContacts::matchFor($userId, (string)$cluster['name'], (string)($cluster['phone'] ?? ''), '');
            }
            $cluster['contact_id'] = is_array($contact) ? (int)$contact['ID'] : 0;
            $cluster['contact_name'] = is_array($contact) ? (string)$contact['NAME'] : '';
            if ($preferContactId > 0 && self::directHit($cluster)) {
                $prefer = MessagesContacts::find($userId, $preferContactId);
                if (is_array($prefer) && self::fitsContact($prefer, $cluster)) {
                    $cluster['contact_id'] = $preferContactId;
                    $cluster['contact_name'] = (string)$prefer['NAME'];
                }
            }
            $cluster['contact_choices'] = MessagesContacts::bindChoices(
                $userId,
                (string)$cluster['name'],
                (string)($cluster['phone'] ?? ''),
                (int)$cluster['contact_id']
            );
            if ($preferContactId > 0) {
                $prefer = MessagesContacts::find($userId, $preferContactId);
                if (is_array($prefer)) {
                    $have = false;
                    foreach ($cluster['contact_choices'] as $choice) {
                        if ((int)($choice['ID'] ?? 0) === $preferContactId) {
                            $have = true;
                            break;
                        }
                    }
                    if (!$have) {
                        array_unshift($cluster['contact_choices'], $prefer);
                    }
                }
            }
        }
        unset($cluster);
        usort($clusters, static function (array $left, array $right): int {
            return (self::directHit($left) ? 0 : 1) <=> (self::directHit($right) ? 0 : 1);
        });
        return $clusters;
    }

    /**
     * Re-read stored chat ids after a connect, then cluster again.
     *
     * @param list<array<string,mixed>> $people
     * @return list<array<string,mixed>>
     */
    public static function refreshFound(int $userId, array $people, int $preferContactId = 0): array
    {
        foreach ($people as &$person) {
            $channels = [];
            foreach (is_array($person['channels'] ?? null) ? $person['channels'] : [] as $channel) {
                if (!is_array($channel)) {
                    continue;
                }
                if ((int)($channel['chat_id'] ?? 0) < 1) {
                    $chat = self::chatForPeer(
                        $userId,
                        (int)($channel['account_id'] ?? 0),
                        (string)($channel['peer_ext'] ?? ''),
                        (string)($channel['chat_ext'] ?? '')
                    );
                    if (is_array($chat) && MessagesPolicy::chatOpen($chat)) {
                        $channel['chat_id'] = (int)$chat['ID'];
                        $channel['chat_ext'] = (string)$chat['EXT_ID'];
                        if ((int)($person['contact_id'] ?? 0) < 1) {
                            $person['contact_id'] = (int)$chat['CONTACT_ID'];
                        }
                    }
                }
                $channels[] = $channel;
            }
            $person['channels'] = $channels;
        }
        unset($person);
        return self::present($userId, $people, $preferContactId);
    }

    /**
     * Phones of contacts found for this query, so the channel search can repeat by number.
     *
     * @param list<array<string,mixed>> $people
     * @return list<string>
     */
    public static function followPhones(int $userId, array $people, string $query): array
    {
        $queryDigits = MessagesContacts::digits($query);
        $phones = [];
        foreach ($people as $person) {
            $phone = MessagesContacts::digits((string)($person['phone'] ?? ''));
            $contactId = (int)($person['contact_id'] ?? 0);
            if ($contactId > 0) {
                $contact = MessagesContacts::find($userId, $contactId);
                if (is_array($contact)) {
                    $phone = MessagesContacts::digits((string)($contact['PHONE'] ?? $phone));
                }
            }
            if ($phone === '' || strlen($phone) < 7 || $phone === $queryDigits) {
                continue;
            }
            $phones[$phone] = $phone;
            if (count($phones) >= 3) {
                break;
            }
        }
        return array_values($phones);
    }

    /**
     * Stored names of local hits, so a Latin query can still ask the channels in the saved spelling.
     *
     * @param list<array<string,mixed>> $people
     * @param list<string> $already
     * @return list<string>
     */
    public static function followNames(int $userId, array $people, string $query, array $already): array
    {
        $out = [];
        foreach ($people as $person) {
            $name = trim((string)($person['name'] ?? ''));
            $contactId = (int)($person['contact_id'] ?? 0);
            if ($contactId > 0) {
                $contact = MessagesContacts::find($userId, $contactId);
                if (is_array($contact)) {
                    $name = trim((string)$contact['NAME']);
                }
            }
            if ($name === '' || MessagesContacts::looksLikePhone($name)) {
                continue;
            }
            if (!MessagesContacts::nameMatches($query, $name) && !MessagesContacts::nameMatches($name, $query)) {
                continue;
            }
            foreach (MessagesContacts::searchQueries($name) as $one) {
                if ($one === '' || in_array($one, $already, true) || in_array($one, $out, true)) {
                    continue;
                }
                $out[] = $one;
                if (count($out) >= 4) {
                    return $out;
                }
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $contact
     * @param array<string,mixed> $cluster
     */
    private static function fitsContact(array $contact, array $cluster): bool
    {
        $phone = MessagesContacts::digits((string)($contact['PHONE'] ?? ''));
        $clusterPhone = MessagesContacts::digits((string)($cluster['phone'] ?? ''));
        if ($phone !== '' && $clusterPhone !== '' && $phone === $clusterPhone) {
            return true;
        }
        return MessagesContacts::namesOverlap((string)($contact['NAME'] ?? ''), (string)($cluster['name'] ?? ''));
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function searchLocal(int $userId, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        return self::local($userId, $query);
    }

    /**
     * @param list<array<string,mixed>> $people
     * @return list<array<string,mixed>>
     */
    public static function filterAccount(array $people, int $accountId): array
    {
        return self::filterAccounts($people, $accountId > 0 ? [$accountId] : []);
    }

    /**
     * @param list<array<string,mixed>> $people
     * @param list<int> $accountIds
     * @return list<array<string,mixed>>
     */
    public static function filterAccounts(array $people, array $accountIds): array
    {
        $accountIds = MessagesSearch::intList($accountIds);
        if ($accountIds === []) {
            return $people;
        }
        return array_values(array_filter($people, static function (array $person) use ($accountIds): bool {
            foreach (is_array($person['channels'] ?? null) ? $person['channels'] : [] as $channel) {
                if (in_array((int)($channel['account_id'] ?? 0), $accountIds, true)) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * Accounts that can search chats on the worker.
     *
     * @return list<array<string,mixed>>
     */
    public static function searchAccounts(int $userId, int $accountId = 0): array
    {
        $accounts = [];
        $all = MessagesRepository::accounts($userId);
        foreach ($all as $account) {
            if ($accountId > 0 && (int)$account['ID'] !== $accountId) {
                continue;
            }
            $provider = MessagesProviders::get((string)$account['PROVIDER']);
            $caps = is_array($provider) ? ($provider['capabilities'] ?? []) : [];
            if (!in_array('search', $caps, true)) {
                continue;
            }
            $account['label'] = MessagesUi::accountLabel($account, $all);
            $accounts[] = $account;
        }
        return $accounts;
    }

    /**
     * @param array<string,mixed> $account
     * @param array<string,true> $seen
     * @return list<array<string,mixed>>
     */
    public static function searchAccount(int $userId, array $account, string $query, array &$seen): array
    {
        $payload = EventBus::emit('messages.provider.find', [
            'provider' => (string)$account['PROVIDER'],
            'account' => $account,
            'query' => trim($query),
            'handled' => false,
            'ok' => false,
            'people' => [],
            'error' => '',
        ]);
        if (empty($payload['handled']) || empty($payload['ok']) || !is_array($payload['people'] ?? null)) {
            return [];
        }
        $people = [];
        foreach ($payload['people'] as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $peer = trim((string)($hit['peer_ext'] ?? ''));
            if ($peer === '') {
                continue;
            }
            $key = (int)$account['ID'] . ':' . $peer;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $hitName = trim((string)($hit['name'] ?? '')) !== '' ? (string)$hit['name'] : $peer;
            $hitPhone = trim((string)($hit['phone'] ?? ''));
            if (array_key_exists('dialog', $hit) && empty($hit['dialog'])) {
                continue;
            }
            $hitUser = ltrim(trim((string)($hit['username'] ?? '')), '@');
            $fitName = $hitUser !== '' ? ($hitName . ' @' . $hitUser) : $hitName;
            if (!self::hitFits($query, $fitName, $hitPhone, $peer)) {
                continue;
            }
            $chat = self::chatForPeer($userId, (int)$account['ID'], $peer, (string)($hit['chat_ext'] ?? ''));
            $kind = in_array((string)($hit['kind'] ?? ''), ['direct', 'group', 'bot', 'channel'], true) ? (string)$hit['kind'] : 'direct';
            if (is_array($chat) && in_array((string)$chat['KIND'], ['direct', 'group', 'bot', 'channel'], true)) {
                $kind = (string)$chat['KIND'];
            }
            if ($kind === 'direct' && str_starts_with($peer, '-')) {
                $kind = 'group';
            }
            $people[] = [
                'name' => $hitName,
                'phone' => $hitPhone,
                'contact_id' => is_array($chat) ? (int)$chat['CONTACT_ID'] : 0,
                'channels' => [[
                    'provider' => (string)$account['PROVIDER'],
                    'label' => MessagesUi::channelLabel((string)$account['PROVIDER']),
                    'title' => is_array($chat) && trim((string)$chat['TITLE']) !== '' ? (string)$chat['TITLE'] : $hitName,
                    'username' => $hitUser,
                    'account_id' => (int)$account['ID'],
                    'account_title' => (string)$account['TITLE'],
                    'peer_ext' => $peer,
                    'chat_id' => is_array($chat) ? (int)$chat['ID'] : 0,
                    'chat_ext' => (string)($hit['chat_ext'] ?? ''),
                    'kind' => $kind,
                    'can_open' => true,
                ]],
            ];
        }
        return $people;
    }

    /**
     * @param list<array<string,mixed>> $people
     * @return array<string,true>
     */
    public static function seenKeys(array $people): array
    {
        $seen = [];
        foreach ($people as $person) {
            foreach (is_array($person['channels'] ?? null) ? $person['channels'] : [] as $channel) {
                $seen[(int)($channel['account_id'] ?? 0) . ':' . (string)($channel['peer_ext'] ?? '')] = true;
            }
        }
        return $seen;
    }

    private static function hitFits(string $query, string $name, string $phone, string $peer): bool
    {
        $digits = MessagesContacts::digits($query);
        if ($digits !== '' && strlen($digits) >= 7) {
            $hitDigits = MessagesContacts::digits($phone . ' ' . $name . ' ' . $peer);
            return $hitDigits !== '' && str_contains($hitDigits, $digits);
        }
        if ($name === '' || $name === $peer || MessagesContacts::looksLikePhone($name)) {
            return true;
        }
        $handle = ltrim(mb_strtolower(trim($query), 'UTF-8'), '@');
        if (preg_match('/^[a-z][a-z0-9_]{3,31}$/', $handle) === 1
            && (mb_stripos($name, $handle, 0, 'UTF-8') !== false || strcasecmp($peer, $handle) === 0)) {
            return true;
        }
        if (MessagesContacts::nameMatches($query, $name) || MessagesContacts::nameMatches($name, $query)) {
            return true;
        }
        foreach (MessagesContacts::nameTokens($query) as $token) {
            if (mb_strlen($token, 'UTF-8') >= 5 && MessagesContacts::nameMatches($token, $name)) {
                return true;
            }
        }
        return false;
    }

    private static function titlesFit(string $posted, string $title): bool
    {
        $posted = MessagesContacts::cleanTitle($posted);
        $title = MessagesContacts::cleanTitle($title);
        if ($posted === '' || $title === '') {
            return true;
        }
        if (MessagesContacts::looksLikePhone($title) || MessagesContacts::looksLikePhone($posted)) {
            return true;
        }
        if (mb_strtolower($posted, 'UTF-8') === mb_strtolower($title, 'UTF-8')) {
            return true;
        }
        if (MessagesContacts::namesOverlap($posted, $title)) {
            return true;
        }
        $a = mb_strtolower($posted, 'UTF-8');
        $b = mb_strtolower($title, 'UTF-8');
        return (mb_strlen($a, 'UTF-8') >= 4 && str_contains($b, $a))
            || (mb_strlen($b, 'UTF-8') >= 4 && str_contains($a, $b));
    }

    /**
     * @return array<string,mixed>
     */
    public static function open(int $userId, int $accountId, string $peerExt, string $name = '', string $phone = '', string $chatExt = '', string $kind = 'direct', int $contactId = 0): array
    {
        $account = MessagesOwner::requireOwned(MessagesRepository::account($userId, $accountId));
        $peerExt = trim($peerExt);
        $chatExt = trim($chatExt);
        $kind = in_array($kind, ['direct', 'group', 'bot', 'channel'], true) ? $kind : 'direct';
        if ($peerExt === '' && $chatExt === '') {
            throw new InvalidArgumentException(t('messages.err.peer'));
        }
        if ($peerExt === '') {
            $peerExt = $chatExt;
        }
        $existing = self::chatForPeer($userId, $accountId, $peerExt, $chatExt);
        if (is_array($existing)) {
            MessagesPolicy::markConnected($userId, (int)$existing['ID']);
            self::rememberPhone($userId, (int)$existing['CONTACT_ID'], $phone);
            self::bindContact($userId, (int)$existing['ID'], $contactId, $name, $phone);
            MessagesPolicy::push($account);
            return MessagesRepository::chat($userId, (int)$existing['ID']) ?? $existing;
        }
        $provider = MessagesProviders::get((string)$account['PROVIDER']);
        $caps = is_array($provider) ? ($provider['capabilities'] ?? []) : [];
        if (!in_array('open', $caps, true)) {
            throw new RuntimeException(t('messages.err.provider'));
        }
        $payload = EventBus::emit('messages.provider.open', [
            'provider' => (string)$account['PROVIDER'],
            'account' => $account,
            'peer_ext' => $peerExt,
            'chat_ext' => $chatExt,
            'kind' => $kind,
            'name' => $name,
            'handled' => false,
            'ok' => false,
            'title' => '',
            'messages' => [],
            'error' => '',
        ]);
        if (empty($payload['handled']) || empty($payload['ok'])) {
            throw new RuntimeException(t('messages.err.open'));
        }
        $chatExt = trim((string)($payload['chat_ext'] ?? ''));
        if ($chatExt === '') {
            throw new RuntimeException(t('messages.err.open'));
        }
        $title = trim((string)($payload['title'] ?? ''));
        $posted = trim($name);
        if ($posted !== '' && $title !== '' && !self::titlesFit($posted, $title)) {
            throw new RuntimeException(t('messages.err.open'));
        }
        if ($title === '' || (MessagesContacts::looksLikePhone($title) && $posted !== '' && !MessagesContacts::looksLikePhone($posted))) {
            $title = $posted !== '' ? $posted : ($title !== '' ? $title : $peerExt);
        }
        $messages = [];
        foreach (is_array($payload['messages'] ?? null) ? $payload['messages'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $text = trim((string)($row['text'] ?? ''));
            $html = trim((string)($row['html'] ?? ''));
            if ($text === '' && !empty($row['hasAttachment'])) {
                $text = '[attachment]';
            }
            if ($text === '' && $html === '') {
                continue;
            }
            $sent = (int)($row['time'] ?? $row['sent_at'] ?? 0);
            if ($sent > 1000000000000) {
                $sent = intdiv($sent, 1000);
            }
            $messages[] = [
                'ext_id' => (string)($row['messageId'] ?? $row['ext_id'] ?? ''),
                'sender_ext' => (string)($row['senderId'] ?? $row['sender_ext'] ?? ''),
                'sender_name' => (string)($row['senderName'] ?? $row['sender_name'] ?? ''),
                'text' => $text,
                'html' => $html,
                'pre' => (string)($row['pre'] ?? ''),
                'clock' => (string)($row['clock'] ?? ''),
                'sent_at' => $sent,
                'edited' => !empty($row['edited']) ? 1 : 0,
                'direction' => !empty($row['isOwnMessage']) || ((string)($row['direction'] ?? '')) === 'out' ? 'out' : 'in',
                'attachments' => MessagesPhotos::fromWorker($row),
            ] + MessagesIngest::forwardFields($row);
        }
        MessagesIngest::applyChats($account, [[
            'ext_id' => $chatExt,
            'kind' => $kind,
            'title' => $title,
            'history_gap' => in_array((string)$account['PROVIDER'], ['sim'], true) && $messages !== [] ? 0 : 1,
            'participants' => $kind === 'direct' ? [
                ['ext_id' => $peerExt, 'name' => $title, 'is_self' => 0],
            ] : [],
            'messages' => $messages,
        ]], true, true);
        $chat = MessagesRepository::chatByExt($accountId, $chatExt);
        if ($chat === null || (int)$chat['USER_ID'] !== $userId) {
            throw new RuntimeException(t('messages.err.open'));
        }
        self::rememberPhone($userId, (int)$chat['CONTACT_ID'], $phone);
        self::bindContact($userId, (int)$chat['ID'], $contactId, $name, $phone);
        MessagesPolicy::push($account);
        return MessagesRepository::chat($userId, (int)$chat['ID']) ?? $chat;
    }

    private static function bindContact(int $userId, int $chatId, int $contactId, string $name, string $phone): void
    {
        $chat = MessagesRepository::chat($userId, $chatId);
        if ($contactId < 1 && is_array($chat) && MessagesContacts::contactManual($chat) && (int)$chat['CONTACT_ID'] < 1) {
            return;
        }
        $kind = is_array($chat) ? (string)$chat['KIND'] : 'direct';
        if ($contactId < 1 && $kind === 'direct') {
            $matched = MessagesContacts::matchFor($userId, $name, $phone, '');
            $contactId = is_array($matched) ? (int)$matched['ID'] : 0;
        }
        if ($contactId > 0) {
            MessagesContacts::attachChat($userId, $chatId, $contactId, true);
            return;
        }
        if (is_array($chat) && $kind !== 'direct') {
            $account = MessagesRepository::account($userId, (int)$chat['ACCOUNT_ID']);
            if (is_array($account)) {
                MessagesContacts::ensureForChat($userId, $account, $chat);
            }
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function local(int $userId, string $query): array
    {
        $digits = preg_replace('/\D+/', '', $query) ?? '';
        $people = [];
        $seenContacts = [];
        $added = 0;
        foreach (MessagesContacts::list($userId, $query) as $contact) {
            $seenContacts[(int)$contact['ID']] = true;
            $people[] = self::personFromContact($userId, $contact);
            $added++;
            if ($added >= 40) {
                break;
            }
        }
        foreach (MessagesRepository::chats($userId) as $chat) {
            if ((string)$chat['KIND'] !== 'direct') {
                continue;
            }
            $title = (string)$chat['TITLE'];
            $phoneHit = $digits !== '' && strlen($digits) >= 7 && str_contains(MessagesContacts::digits($title), $digits);
            if (!$phoneHit && !MessagesContacts::nameMatches($query, $title)) {
                continue;
            }
            $contactId = (int)$chat['CONTACT_ID'];
            if ($contactId > 0 && isset($seenContacts[$contactId])) {
                continue;
            }
            if ($contactId > 0) {
                $contact = MessagesContacts::find($userId, $contactId);
                if (is_array($contact)) {
                    $seenContacts[$contactId] = true;
                    $people[] = self::personFromContact($userId, $contact);
                    continue;
                }
            }
            $people[] = [
                'name' => $title,
                'phone' => '',
                'contact_id' => $contactId,
                'channels' => [self::channelFromChat($chat, '')],
            ];
        }
        return $people;
    }

    /**
     * @param array<string,mixed> $contact
     * @return array<string,mixed>
     */
    private static function personFromContact(int $userId, array $contact): array
    {
        $channels = [];
        foreach (MessagesContacts::links($userId, (int)$contact['ID']) as $link) {
            $chat = (int)$link['CHAT_ID'] > 0 ? MessagesRepository::chat($userId, (int)$link['CHAT_ID']) : null;
            $channels[] = [
                'provider' => (string)$link['PROVIDER'],
                'label' => MessagesUi::channelLabel((string)$link['PROVIDER']),
                'title' => is_array($chat) ? (string)$chat['TITLE'] : (string)$contact['NAME'],
                'account_id' => (int)$link['ACCOUNT_ID'],
                'account_title' => (string)$link['ACCOUNT_TITLE'],
                'peer_ext' => (string)$link['PEER_EXT'],
                'chat_id' => is_array($chat) ? (int)$chat['ID'] : (int)$link['CHAT_ID'],
                'chat_ext' => is_array($chat) ? (string)$chat['EXT_ID'] : '',
                'kind' => is_array($chat) ? (string)$chat['KIND'] : 'direct',
                'can_open' => true,
            ];
        }
        return [
            'name' => (string)$contact['NAME'],
            'phone' => (string)($contact['PHONE'] ?? ''),
            'contact_id' => (int)$contact['ID'],
            'channels' => $channels,
        ];
    }

    /**
     * @param array<string,mixed> $chat
     * @return array<string,mixed>
     */
    private static function channelFromChat(array $chat, string $peer): array
    {
        return [
            'provider' => (string)($chat['PROVIDER'] ?? ''),
            'label' => MessagesUi::channelLabel((string)($chat['PROVIDER'] ?? '')),
            'title' => (string)($chat['TITLE'] ?? ''),
            'account_id' => (int)$chat['ACCOUNT_ID'],
            'account_title' => (string)($chat['ACCOUNT_TITLE'] ?? ''),
            'peer_ext' => $peer,
            'chat_id' => (int)$chat['ID'],
            'chat_ext' => (string)$chat['EXT_ID'],
            'kind' => (string)$chat['KIND'],
            'can_open' => true,
        ];
    }

    /**
     * @param array<string,mixed> $person
     * @return array<string,mixed>
     */
    private static function withChannelTitles(array $person): array
    {
        $name = trim((string)($person['name'] ?? ''));
        $channels = [];
        foreach (is_array($person['channels'] ?? null) ? $person['channels'] : [] as $channel) {
            if (!is_array($channel)) {
                continue;
            }
            if (trim((string)($channel['title'] ?? '')) === '') {
                $channel['title'] = $name;
            }
            $channels[] = $channel;
        }
        $person['channels'] = $channels;
        return $person;
    }

    /** @param array<string,mixed> $person */
    private static function directHit(array $person): bool
    {
        $channels = is_array($person['channels'] ?? null) ? $person['channels'] : [];
        if ($channels === []) {
            return true;
        }
        foreach ($channels as $channel) {
            if (!is_array($channel)) {
                continue;
            }
            $kind = (string)($channel['kind'] ?? 'direct');
            if ($kind === '' || $kind === 'direct') {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,mixed>|null */
    private static function chatForPeer(int $userId, int $accountId, string $peerExt, string $chatExt): ?array
    {
        if ($chatExt !== '') {
            $byExt = MessagesRepository::chatByExt($accountId, $chatExt);
            if (is_array($byExt) && (int)$byExt['USER_ID'] === $userId) {
                return $byExt;
            }
        }
        $st = Database::pdo()->prepare(
            'SELECT CHAT_ID FROM base_messages_contact_links WHERE USER_ID = ? AND ACCOUNT_ID = ? AND PEER_EXT = ? LIMIT 1'
        );
        $st->execute([$userId, $accountId, $peerExt]);
        $chatId = (int)$st->fetchColumn();
        if ($chatId > 0) {
            return MessagesRepository::chat($userId, $chatId);
        }
        $st = Database::pdo()->prepare(
            'SELECT c.* FROM base_messages_participants p
             INNER JOIN base_messages_chats c ON c.ID = p.CHAT_ID
             WHERE p.USER_ID = ? AND c.ACCOUNT_ID = ? AND p.EXT_ID = ? AND p.IS_SELF = 0 AND c.KIND = ?
             LIMIT 1'
        );
        $st->execute([$userId, $accountId, $peerExt, 'direct']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private static function rememberPhone(int $userId, int $contactId, string $phone): void
    {
        MessagesContacts::rememberPhone($userId, $contactId, $phone);
    }
}
