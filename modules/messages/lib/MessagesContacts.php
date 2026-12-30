<?php
declare(strict_types=1);

/** Personal contacts stay separate from CRM. Linking a client does not publish history. */
final class MessagesContacts
{
    /**
     * @param array<string,mixed> $account
     * @param array<string,mixed> $chat
     */
    public static function ensureForDirect(int $userId, array $account, array $chat): void
    {
        if ((string)$chat['KIND'] !== 'direct' || (int)$chat['CONTACT_ID'] > 0) {
            return;
        }
        if (self::contactManual($chat)) {
            return;
        }
        $st = Database::pdo()->prepare(
            'SELECT EXT_ID, NAME FROM base_messages_participants WHERE CHAT_ID = ? AND USER_ID = ? AND IS_SELF = 0 ORDER BY ID LIMIT 1'
        );
        $st->execute([(int)$chat['ID'], $userId]);
        $peer = $st->fetch(PDO::FETCH_ASSOC);
        $peerExt = is_array($peer) ? (string)$peer['EXT_ID'] : (string)$chat['EXT_ID'];
        $name = self::cleanTitle(is_array($peer) && trim((string)$peer['NAME']) !== '' ? (string)$peer['NAME'] : (string)$chat['TITLE']);
        $link = Database::pdo()->prepare(
            'SELECT CONTACT_ID FROM base_messages_contact_links WHERE USER_ID = ? AND ACCOUNT_ID = ? AND PEER_EXT = ? LIMIT 1'
        );
        $link->execute([$userId, (int)$account['ID'], $peerExt]);
        $contactId = (int)$link->fetchColumn();
        if ($contactId < 1) {
            $matched = self::matchFor($userId, $name, '', '');
            if (is_array($matched)) {
                $contactId = (int)$matched['ID'];
            } else {
                Database::pdo()->prepare(
                    'INSERT INTO base_messages_contacts (USER_ID, NAME, CLIENT_ID, NOTE, CREATED_AT) VALUES (?, ?, 0, ?, ?)'
                )->execute([$userId, mb_substr($name, 0, 190, 'UTF-8'), '', time()]);
                $contactId = (int)Database::pdo()->lastInsertId();
            }
            Database::pdo()->prepare(
                'INSERT INTO base_messages_contact_links (USER_ID, CONTACT_ID, ACCOUNT_ID, PEER_EXT, CHAT_ID) VALUES (?, ?, ?, ?, ?)'
            )->execute([$userId, $contactId, (int)$account['ID'], $peerExt, (int)$chat['ID']]);
        }
        Database::pdo()->prepare('UPDATE base_messages_chats SET CONTACT_ID = ? WHERE ID = ? AND USER_ID = ?')
            ->execute([$contactId, (int)$chat['ID'], $userId]);
    }

    /**
     * A connected group, bot, or channel gets its own contact so the contacts list can open it.
     *
     * @param array<string,mixed> $account
     * @param array<string,mixed> $chat
     */
    public static function ensureForChat(int $userId, array $account, array $chat): void
    {
        $kind = (string)($chat['KIND'] ?? '');
        if ($kind === 'direct') {
            self::ensureForDirect($userId, $account, $chat);
            return;
        }
        if (!in_array($kind, ['group', 'bot', 'channel'], true)) {
            return;
        }
        if ((int)($chat['CONTACT_ID'] ?? 0) > 0 || self::contactManual($chat)) {
            return;
        }
        if ((int)($chat['CONNECTED'] ?? 0) !== 1) {
            return;
        }
        $name = self::cleanTitle((string)($chat['TITLE'] ?? ''));
        if ($name === '') {
            $name = trim((string)($chat['EXT_ID'] ?? ''));
        }
        if ($name === '') {
            return;
        }
        $peerExt = trim((string)($chat['EXT_ID'] ?? ''));
        $contactId = 0;
        if ($peerExt !== '') {
            $link = Database::pdo()->prepare(
                'SELECT CONTACT_ID FROM base_messages_contact_links WHERE USER_ID = ? AND ACCOUNT_ID = ? AND PEER_EXT = ? LIMIT 1'
            );
            $link->execute([$userId, (int)$account['ID'], $peerExt]);
            $contactId = (int)$link->fetchColumn();
        }
        if ($contactId < 1) {
            Database::pdo()->prepare(
                'INSERT INTO base_messages_contacts (USER_ID, NAME, CLIENT_ID, NOTE, CREATED_AT) VALUES (?, ?, 0, ?, ?)'
            )->execute([$userId, mb_substr($name, 0, 190, 'UTF-8'), '', time()]);
            $contactId = (int)Database::pdo()->lastInsertId();
            if ($peerExt !== '') {
                Database::pdo()->prepare(
                    'INSERT INTO base_messages_contact_links (USER_ID, CONTACT_ID, ACCOUNT_ID, PEER_EXT, CHAT_ID) VALUES (?, ?, ?, ?, ?)'
                )->execute([$userId, $contactId, (int)$account['ID'], $peerExt, (int)$chat['ID']]);
            }
        }
        Database::pdo()->prepare('UPDATE base_messages_chats SET CONTACT_ID = ? WHERE ID = ? AND USER_ID = ?')
            ->execute([$contactId, (int)$chat['ID'], $userId]);
    }

    /** Give already connected groups, bots, and channels a contact if they have none. */
    public static function ensureConnectedChats(int $userId): void
    {
        foreach (MessagesRepository::chats($userId) as $chat) {
            if ((int)($chat['CONNECTED'] ?? 0) !== 1 || (int)($chat['CONTACT_ID'] ?? 0) > 0) {
                continue;
            }
            $account = MessagesRepository::account($userId, (int)$chat['ACCOUNT_ID']);
            if (!is_array($account)) {
                continue;
            }
            self::ensureForChat($userId, $account, $chat);
        }
    }

    /**
     * @param array<string,mixed> $chat
     */
    public static function refreshNameFromChat(int $userId, array $chat, string $title, string $previousTitle = ''): void
    {
        $title = mb_substr(trim($title), 0, 190, 'UTF-8');
        $contactId = (int)($chat['CONTACT_ID'] ?? 0);
        $ext = trim((string)($chat['EXT_ID'] ?? ''));
        $previousTitle = trim($previousTitle);
        if ($contactId < 1 || $title === '' || $title === $ext) {
            return;
        }
        $contact = self::find($userId, $contactId);
        if ($contact === null) {
            return;
        }
        $current = trim((string)$contact['NAME']);
        if (self::looksLikePhone($title) && $current !== '' && !self::looksLikePhone($current)) {
            return;
        }
        if ($current !== '' && $current !== $ext && $current !== $previousTitle && $current !== trim((string)$chat['TITLE']) && !self::looksLikePhone($current)) {
            return;
        }
        $next = self::preferName($current, $title);
        if ($next === '' || $next === $current) {
            return;
        }
        Database::pdo()->prepare('UPDATE base_messages_contacts SET NAME = ? WHERE ID = ? AND USER_ID = ?')
            ->execute([$next, $contactId, $userId]);
    }

    /**
     * A direct chat used to store the dialog id as the peer. Replace that link once the real peer is known.
     *
     * @param array<string,mixed> $account
     * @param array<string,mixed> $chat
     */
    public static function retargetDirectPeer(int $userId, array $account, array $chat, string $chatExt): void
    {
        if ((string)$chat['KIND'] !== 'direct') {
            return;
        }
        $st = Database::pdo()->prepare(
            'SELECT EXT_ID FROM base_messages_participants WHERE CHAT_ID = ? AND USER_ID = ? AND IS_SELF = 0 ORDER BY ID DESC LIMIT 1'
        );
        $st->execute([(int)$chat['ID'], $userId]);
        $peer = trim((string)$st->fetchColumn());
        if ($peer === '' || $peer === $chatExt) {
            return;
        }
        Database::pdo()->prepare(
            'DELETE FROM base_messages_participants WHERE CHAT_ID = ? AND USER_ID = ? AND EXT_ID = ? AND IS_SELF = 0'
        )->execute([(int)$chat['ID'], $userId, $chatExt]);
        $contactId = (int)($chat['CONTACT_ID'] ?? 0);
        if ($contactId < 1) {
            return;
        }
        $taken = Database::pdo()->prepare(
            'SELECT ID FROM base_messages_contact_links WHERE USER_ID = ? AND ACCOUNT_ID = ? AND PEER_EXT = ? AND CONTACT_ID <> ? LIMIT 1'
        );
        $taken->execute([$userId, (int)$account['ID'], $peer, $contactId]);
        if ((int)$taken->fetchColumn() > 0) {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_messages_contact_links SET PEER_EXT = ?, CHAT_ID = ? WHERE USER_ID = ? AND CONTACT_ID = ? AND ACCOUNT_ID = ? AND PEER_EXT = ?'
        )->execute([$peer, (int)$chat['ID'], $userId, $contactId, (int)$account['ID'], $chatExt]);
    }

    /** @return array<string,mixed>|null */
    public static function find(int $userId, int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_contacts WHERE ID = ? AND USER_ID = ? LIMIT 1');
        $st->execute([$id, $userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public static function digits(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
    }

    public static function cleanTitle(string $title): string
    {
        $title = trim($title);
        if ($title === '') {
            return '';
        }
        static $previewRe = null;
        if ($previewRe === null) {
            $previewRe = I18n::wordsRe('messages.words.own_preview');
        }
        $title = preg_replace('/' . $previewRe . '.*$/u', '', $title) ?? $title;
        $title = preg_replace('/\s+[·•].*$/u', '', $title) ?? $title;
        return trim($title);
    }

    /** @return list<string> */
    public static function nameTokens(string $name): array
    {
        $name = mb_strtolower(self::cleanTitle($name), 'UTF-8');
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $name) ?: [];
        $out = [];
        foreach ($parts as $part) {
            if (mb_strlen($part, 'UTF-8') >= 3) {
                $out[$part] = $part;
            }
        }
        return array_values($out);
    }

    public static function namesOverlap(string $a, string $b): bool
    {
        return self::tokensOverlap(self::nameTokens($a), self::nameTokens($b));
    }

    /**
     * Search queries for one person: the written name, the reverse order, the longest word, and its Latin form.
     *
     * @return list<string>
     */
    public static function searchQueries(string $name, string $phone = ''): array
    {
        $out = [];
        $add = static function (string $value) use (&$out): void {
            $value = trim($value);
            if ($value !== '' && !in_array($value, $out, true)) {
                $out[] = $value;
            }
        };
        $tokens = self::nameTokens($name);
        $clean = implode(' ', $tokens);
        $add($clean !== '' ? $clean : self::cleanTitle($name));
        if (count($tokens) > 1) {
            $add(implode(' ', array_reverse($tokens)));
        }
        $longest = '';
        foreach ($tokens as $token) {
            if (mb_strlen($token, 'UTF-8') > mb_strlen($longest, 'UTF-8')) {
                $longest = $token;
            }
        }
        if ($longest !== '' && $longest !== $clean) {
            $add($longest);
        }
        $latin = self::latin($longest !== '' ? $longest : $clean);
        if ($latin !== '' && $latin !== mb_strtolower($longest, 'UTF-8')) {
            $add($latin);
        }
        $digits = self::digits($phone);
        if (strlen($digits) >= 7) {
            $add($digits);
        }
        return $out;
    }

    /** True when every significant word of the query is in the name, in any order and either script. */
    public static function nameMatches(string $query, string $name): bool
    {
        $need = self::nameTokens($query);
        if ($need === []) {
            $query = mb_strtolower(trim($query), 'UTF-8');
            return $query !== '' && mb_stripos(self::cleanTitle($name), $query, 0, 'UTF-8') !== false;
        }
        $have = self::nameTokens($name);
        $latinHave = [];
        foreach ($have as $token) {
            $latinHave[self::latin($token)] = true;
            $latinHave[$token] = true;
        }
        foreach ($need as $token) {
            $latin = self::latin($token);
            if (isset($latinHave[$token]) || ($latin !== '' && isset($latinHave[$latin]))) {
                continue;
            }
            $found = false;
            foreach ($have as $candidate) {
                if (mb_stripos($candidate, $token, 0, 'UTF-8') !== false || ($latin !== '' && mb_stripos(self::latin($candidate), $latin, 0, 'UTF-8') !== false)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }
        return true;
    }

    public static function latin(string $text): string
    {
        $text = mb_strtolower(str_replace('ё', 'е', trim($text)), 'UTF-8');
        $map = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ж' => 'zh', 'з' => 'z',
            'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p',
            'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch',
            'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        ];
        $out = '';
        $len = mb_strlen($text, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($text, $i, 1, 'UTF-8');
            $out .= $map[$ch] ?? $ch;
        }
        return $out;
    }

    /**
     * Contacts that already have a linked chat.
     *
     * @return list<array<string,mixed>>
     */
    public static function listWithChats(int $userId, string $q = ''): array
    {
        $st = Database::pdo()->prepare(
            'SELECT DISTINCT CONTACT_ID FROM base_messages_contact_links WHERE USER_ID = ? AND CONTACT_ID > 0
             UNION
             SELECT DISTINCT CONTACT_ID FROM base_messages_chats WHERE USER_ID = ? AND CONTACT_ID > 0 AND CONNECTED = 1'
        );
        $st->execute([$userId, $userId]);
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $ids[(int)$id] = true;
        }
        $out = [];
        foreach (self::list($userId, $q) as $row) {
            if (isset($ids[(int)$row['ID']])) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * @param list<string> $ta
     * @param list<string> $tb
     */
    private static function tokensOverlap(array $ta, array $tb): bool
    {
        if ($ta === [] || $tb === []) {
            return false;
        }
        $hit = array_values(array_intersect($ta, $tb));
        if (count($hit) >= 2) {
            return true;
        }
        return count($hit) === 1 && count($ta) === 1 && count($tb) === 1 && mb_strlen($hit[0], 'UTF-8') >= 5;
    }

    /** @return array<string,mixed>|null */
    public static function matchFor(int $userId, string $name, string $phone = '', string $email = ''): ?array
    {
        $phone = self::digits($phone);
        $email = self::email($email);
        $name = self::cleanTitle($name);
        $hits = [];
        foreach (self::list($userId) as $row) {
            $rowPhone = self::digits((string)($row['PHONE'] ?? ''));
            if ($phone !== '' && $rowPhone !== '' && $rowPhone === $phone) {
                return $row;
            }
            $rowEmail = self::email((string)($row['EMAIL'] ?? ''));
            if ($email !== '' && $rowEmail !== '' && $rowEmail === $email) {
                return $row;
            }
            if ($name !== '' && self::namesOverlap($name, (string)$row['NAME'])) {
                $hits[] = $row;
            }
        }
        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Contacts that can be bound to this person: the chosen card, the same phone, or a similar name.
     *
     * @return list<array<string,mixed>>
     */
    public static function bindChoices(int $userId, string $name, string $phone, int $selectedId = 0): array
    {
        $phone = self::digits($phone);
        $name = self::cleanTitle($name);
        $out = [];
        $seen = [];
        foreach (self::list($userId) as $row) {
            $id = (int)$row['ID'];
            $samePhone = $phone !== '' && self::digits((string)($row['PHONE'] ?? '')) === $phone;
            if ($id !== $selectedId && !$samePhone && ($name === '' || !self::namesOverlap($name, (string)$row['NAME']))) {
                continue;
            }
            $out[] = $row;
            $seen[$id] = true;
        }
        if ($selectedId > 0 && !isset($seen[$selectedId])) {
            $row = self::find($userId, $selectedId);
            if (is_array($row)) {
                array_unshift($out, $row);
            }
        }
        return $out;
    }

    public static function attachChat(int $userId, int $chatId, int $contactId, bool $manual = false): void
    {
        $chat = MessagesOwner::requireOwned(MessagesRepository::chat($userId, $chatId));
        MessagesOwner::requireOwned(self::find($userId, $contactId));
        $oldId = (int)$chat['CONTACT_ID'];
        if (Database::columnExists('base_messages_chats', 'CONTACT_MANUAL')) {
            Database::pdo()->prepare('UPDATE base_messages_chats SET CONTACT_ID = ?, CONTACT_MANUAL = ? WHERE ID = ? AND USER_ID = ?')
                ->execute([$contactId, $manual || self::contactManual($chat) ? 1 : 0, $chatId, $userId]);
        } else {
            Database::pdo()->prepare('UPDATE base_messages_chats SET CONTACT_ID = ? WHERE ID = ? AND USER_ID = ?')
                ->execute([$contactId, $chatId, $userId]);
        }
        $moved = Database::pdo()->prepare('UPDATE base_messages_contact_links SET CONTACT_ID = ? WHERE USER_ID = ? AND CHAT_ID = ?');
        $moved->execute([$contactId, $userId, $chatId]);
        if ($moved->rowCount() < 1) {
            self::ensureChatLink($userId, $chat, $contactId);
        }
        if ($oldId > 0 && $oldId !== $contactId) {
            $left = Database::pdo()->prepare('SELECT COUNT(*) FROM base_messages_contact_links WHERE USER_ID = ? AND CONTACT_ID = ?');
            $left->execute([$userId, $oldId]);
            if ((int)$left->fetchColumn() === 0) {
                Database::pdo()->prepare('DELETE FROM base_messages_contacts WHERE ID = ? AND USER_ID = ?')->execute([$oldId, $userId]);
            }
        }
    }

    public static function looksLikePhone(string $name): bool
    {
        $name = trim($name);
        if ($name === '') {
            return false;
        }
        $digits = self::digits($name);
        return strlen($digits) >= 8 && preg_match('/^[+\d\s().\-]+$/', $name) === 1;
    }

    public static function preferName(string $current, string $incoming): string
    {
        $current = trim($current);
        $incoming = trim($incoming);
        if ($incoming === '') {
            return $current;
        }
        if ($current === '' || self::looksLikePhone($current) || $current === $incoming) {
            return self::looksLikePhone($incoming) && $current !== '' && !self::looksLikePhone($current) ? $current : $incoming;
        }
        return $current;
    }

    public static function email(string $email): string
    {
        $email = strtolower(trim($email));
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 190, 'UTF-8') : '';
    }

    public static function rememberPhone(int $userId, int $contactId, string $phone): void
    {
        $digits = self::digits($phone);
        if ($contactId < 1 || $digits === '' || !Database::columnExists('base_messages_contacts', 'PHONE')) {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_messages_contacts SET PHONE = ? WHERE ID = ? AND USER_ID = ? AND PHONE = ?'
        )->execute([mb_substr($digits, 0, 32, 'UTF-8'), $contactId, $userId, '']);
    }

    public static function list(int $userId, string $q = ''): array
    {
        $sql = 'SELECT * FROM base_messages_contacts WHERE USER_ID = ? ORDER BY NAME, ID LIMIT 5000';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$userId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $q = trim($q);
        if ($q === '') {
            return $rows;
        }
        $digits = self::digits($q);
        $email = self::email($q);
        $out = [];
        foreach ($rows as $row) {
            $phone = self::digits((string)($row['PHONE'] ?? ''));
            $rowEmail = self::email((string)($row['EMAIL'] ?? ''));
            if (self::nameMatches($q, (string)($row['NAME'] ?? ''))
                || ($digits !== '' && $phone !== '' && str_contains($phone, $digits))
                || ($email !== '' && $rowEmail !== '' && str_contains($rowEmail, $email))
                || ($email === '' && $rowEmail !== '' && mb_stripos($rowEmail, $q, 0, 'UTF-8') !== false)
            ) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function links(int $userId, int $contactId): array
    {
        $st = Database::pdo()->prepare(
            'SELECT l.*, a.PROVIDER, a.TITLE AS ACCOUNT_TITLE, c.TITLE AS CHAT_TITLE, c.KIND
             FROM base_messages_contact_links l
             INNER JOIN base_messages_accounts a ON a.ID = l.ACCOUNT_ID
             LEFT JOIN base_messages_chats c ON c.ID = l.CHAT_ID
             WHERE l.USER_ID = ? AND l.CONTACT_ID = ?
             ORDER BY l.ID'
        );
        $st->execute([$userId, $contactId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$row) {
            if ((int)($row['CHAT_ID'] ?? 0) > 0) {
                continue;
            }
            $chat = Database::pdo()->prepare(
                'SELECT ID, TITLE, KIND FROM base_messages_chats WHERE USER_ID = ? AND ACCOUNT_ID = ? AND CONTACT_ID = ? AND CONNECTED = 1 ORDER BY ID DESC LIMIT 1'
            );
            $chat->execute([$userId, (int)$row['ACCOUNT_ID'], $contactId]);
            $found = $chat->fetch(PDO::FETCH_ASSOC);
            if (is_array($found)) {
                $row['CHAT_ID'] = (int)$found['ID'];
                $row['CHAT_TITLE'] = (string)$found['TITLE'];
                $row['KIND'] = (string)$found['KIND'];
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * Channel marks for a contacts table, in one query.
     *
     * @param list<int> $contactIds
     * @return array<int, list<array<string,mixed>>>
     */
    public static function linksForContacts(int $userId, array $contactIds): array
    {
        $ids = [];
        foreach ($contactIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $args = array_merge([$userId], array_values($ids));
        $st = Database::pdo()->prepare(
            'SELECT l.CONTACT_ID, l.ACCOUNT_ID, l.PEER_EXT, l.CHAT_ID, a.PROVIDER
             FROM base_messages_contact_links l
             INNER JOIN base_messages_accounts a ON a.ID = l.ACCOUNT_ID
             WHERE l.USER_ID = ? AND l.CONTACT_ID IN (' . $placeholders . ')
             ORDER BY l.ID'
        );
        $st->execute($args);
        $out = [];
        $missing = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $contactId = (int)$row['CONTACT_ID'];
            if ((int)$row['CHAT_ID'] < 1) {
                $missing[$contactId] = true;
            }
            $out[$contactId][] = $row;
        }
        if ($missing === []) {
            return $out;
        }
        $chat = Database::pdo()->prepare(
            'SELECT ID, ACCOUNT_ID, CONTACT_ID FROM base_messages_chats
             WHERE USER_ID = ? AND CONNECTED = 1 AND CONTACT_ID IN (' . $placeholders . ')
             ORDER BY ID DESC'
        );
        $chat->execute($args);
        $found = [];
        foreach ($chat->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $key = (int)$row['CONTACT_ID'] . ':' . (int)$row['ACCOUNT_ID'];
            if (!isset($found[$key])) {
                $found[$key] = (int)$row['ID'];
            }
        }
        foreach ($out as $contactId => $links) {
            foreach ($links as $i => $link) {
                if ((int)$link['CHAT_ID'] > 0) {
                    continue;
                }
                $key = $contactId . ':' . (int)$link['ACCOUNT_ID'];
                if (isset($found[$key])) {
                    $out[$contactId][$i]['CHAT_ID'] = $found[$key];
                }
            }
        }
        return $out;
    }

    public static function save(int $userId, int $id, string $name, string $note, string $phone = '', string $email = ''): int
    {
        $name = mb_substr(trim($name), 0, 190, 'UTF-8');
        if ($name === '') {
            throw new InvalidArgumentException(t('messages.err.contact_name'));
        }
        $note = mb_substr(trim($note), 0, 255, 'UTF-8');
        $phone = mb_substr(self::digits($phone), 0, 32, 'UTF-8');
        $email = self::email($email);
        $hasPhone = Database::columnExists('base_messages_contacts', 'PHONE');
        $hasEmail = Database::columnExists('base_messages_contacts', 'EMAIL');
        if ($id > 0) {
            MessagesOwner::requireOwned(self::find($userId, $id));
            $sql = 'UPDATE base_messages_contacts SET NAME = ?, NOTE = ?';
            $args = [$name, $note];
            if ($hasPhone) {
                $sql .= ', PHONE = ?';
                $args[] = $phone;
            }
            if ($hasEmail) {
                $sql .= ', EMAIL = ?';
                $args[] = $email;
            }
            $sql .= ' WHERE ID = ? AND USER_ID = ?';
            $args[] = $id;
            $args[] = $userId;
            Database::pdo()->prepare($sql)->execute($args);
            return $id;
        }
        $cols = 'USER_ID, NAME, CLIENT_ID, NOTE, CREATED_AT';
        $vals = '?, ?, 0, ?, ?';
        $args = [$userId, $name, $note, time()];
        if ($hasPhone) {
            $cols .= ', PHONE';
            $vals .= ', ?';
            $args[] = $phone;
        }
        if ($hasEmail) {
            $cols .= ', EMAIL';
            $vals .= ', ?';
            $args[] = $email;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_messages_contacts (' . $cols . ') VALUES (' . $vals . ')'
        )->execute($args);
        return (int)Database::pdo()->lastInsertId();
    }

    public static function merge(int $userId, int $keepId, int $dropId): void
    {
        if ($keepId === $dropId) {
            return;
        }
        $keep = MessagesOwner::requireOwned(self::find($userId, $keepId));
        $drop = MessagesOwner::requireOwned(self::find($userId, $dropId));
        $pdo = Database::pdo();
        $phone = trim((string)($keep['PHONE'] ?? ''));
        $email = trim((string)($keep['EMAIL'] ?? ''));
        $clientId = (int)($keep['CLIENT_ID'] ?? 0);
        if ($phone === '') {
            $phone = self::digits((string)($drop['PHONE'] ?? ''));
        }
        if ($email === '') {
            $email = self::email((string)($drop['EMAIL'] ?? ''));
        }
        if ($clientId < 1) {
            $clientId = (int)($drop['CLIENT_ID'] ?? 0);
        }
        $sets = [];
        $args = [];
        if (Database::columnExists('base_messages_contacts', 'PHONE')) {
            $sets[] = 'PHONE = ?';
            $args[] = $phone;
        }
        if (Database::columnExists('base_messages_contacts', 'EMAIL')) {
            $sets[] = 'EMAIL = ?';
            $args[] = $email;
        }
        $sets[] = 'CLIENT_ID = ?';
        $args[] = $clientId;
        $args[] = $keepId;
        $args[] = $userId;
        $pdo->prepare('UPDATE base_messages_contacts SET ' . implode(', ', $sets) . ' WHERE ID = ? AND USER_ID = ?')
            ->execute($args);
        $pdo->prepare('UPDATE base_messages_contact_links SET CONTACT_ID = ? WHERE USER_ID = ? AND CONTACT_ID = ?')
            ->execute([$keepId, $userId, $dropId]);
        $pdo->prepare('UPDATE base_messages_chats SET CONTACT_ID = ? WHERE USER_ID = ? AND CONTACT_ID = ?')
            ->execute([$keepId, $userId, $dropId]);
        $pdo->prepare('UPDATE base_messages_group_members SET CONTACT_ID = ? WHERE USER_ID = ? AND CONTACT_ID = ?')
            ->execute([$keepId, $userId, $dropId]);
        $pdo->prepare('DELETE FROM base_messages_contacts WHERE ID = ? AND USER_ID = ?')->execute([$dropId, $userId]);
    }

    public static function split(int $userId, int $linkId): int
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_contact_links WHERE ID = ? AND USER_ID = ? LIMIT 1');
        $st->execute([$linkId, $userId]);
        $link = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link)) {
            throw new InvalidArgumentException(t('messages.err.not_found'));
        }
        $chat = (int)$link['CHAT_ID'] > 0 ? MessagesRepository::chat($userId, (int)$link['CHAT_ID']) : null;
        $name = is_array($chat) ? (string)$chat['TITLE'] : (string)$link['PEER_EXT'];
        $newId = self::save($userId, 0, $name, '');
        Database::pdo()->prepare('UPDATE base_messages_contact_links SET CONTACT_ID = ? WHERE ID = ? AND USER_ID = ?')
            ->execute([$newId, $linkId, $userId]);
        if (is_array($chat)) {
            Database::pdo()->prepare('UPDATE base_messages_chats SET CONTACT_ID = ? WHERE ID = ? AND USER_ID = ?')
                ->execute([$newId, (int)$chat['ID'], $userId]);
        }
        return $newId;
    }

    /**
     * Unbind a chat from its contact. The chat and its messages stay in the inbox.
     */
    public static function detachChat(int $userId, int $chatId, int $contactId = 0): void
    {
        $chat = MessagesOwner::requireOwned(MessagesRepository::chat($userId, $chatId));
        $bound = (int)$chat['CONTACT_ID'];
        if ($contactId > 0 && $bound > 0 && $bound !== $contactId) {
            throw new InvalidArgumentException(t('messages.err.not_found'));
        }
        if ($bound < 1 && $contactId < 1) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_messages_contact_links WHERE USER_ID = ? AND CHAT_ID = ?')
            ->execute([$userId, $chatId]);
        if (Database::columnExists('base_messages_chats', 'CONTACT_MANUAL')) {
            Database::pdo()->prepare('UPDATE base_messages_chats SET CONTACT_ID = 0, CONTACT_MANUAL = 1 WHERE ID = ? AND USER_ID = ?')
                ->execute([$chatId, $userId]);
        } else {
            Database::pdo()->prepare('UPDATE base_messages_chats SET CONTACT_ID = 0 WHERE ID = ? AND USER_ID = ?')
                ->execute([$chatId, $userId]);
        }
    }

    /** @param array<string,mixed> $chat */
    public static function contactManual(array $chat): bool
    {
        return (int)($chat['CONTACT_MANUAL'] ?? 0) === 1;
    }

    /**
     * @param array<string,mixed> $chat
     */
    private static function ensureChatLink(int $userId, array $chat, int $contactId): void
    {
        $peer = (string)$chat['EXT_ID'];
        $st = Database::pdo()->prepare(
            'SELECT EXT_ID FROM base_messages_participants WHERE CHAT_ID = ? AND USER_ID = ? AND IS_SELF = 0 ORDER BY ID LIMIT 1'
        );
        $st->execute([(int)$chat['ID'], $userId]);
        $found = trim((string)$st->fetchColumn());
        if ($found !== '') {
            $peer = $found;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_messages_contact_links (USER_ID, CONTACT_ID, ACCOUNT_ID, PEER_EXT, CHAT_ID) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE CONTACT_ID = VALUES(CONTACT_ID), CHAT_ID = VALUES(CHAT_ID)'
        )->execute([$userId, $contactId, (int)$chat['ACCOUNT_ID'], $peer, (int)$chat['ID']]);
    }

    /**
     * @param list<int|string> $ids
     */
    public static function deleteByIds(int $userId, array $ids): int
    {
        $done = 0;
        $pdo = Database::pdo();
        foreach ($ids as $raw) {
            $id = (int)$raw;
            if ($id < 1 || self::find($userId, $id) === null) {
                continue;
            }
            $pdo->prepare('UPDATE base_messages_chats SET CONTACT_ID = 0 WHERE USER_ID = ? AND CONTACT_ID = ?')
                ->execute([$userId, $id]);
            $pdo->prepare('DELETE FROM base_messages_contact_links WHERE USER_ID = ? AND CONTACT_ID = ?')
                ->execute([$userId, $id]);
            $pdo->prepare('DELETE FROM base_messages_group_members WHERE USER_ID = ? AND CONTACT_ID = ?')
                ->execute([$userId, $id]);
            $pdo->prepare('DELETE FROM base_messages_contacts WHERE ID = ? AND USER_ID = ?')
                ->execute([$id, $userId]);
            $done++;
        }
        return $done;
    }

    public static function linkClient(int $userId, int $contactId, int $clientId): void
    {
        MessagesOwner::requireOwned(self::find($userId, $contactId));
        if ($clientId > 0) {
            if (!ModuleManager::isEnabled('clients') || !class_exists('ClientsRepository', false)) {
                throw new RuntimeException(t('messages.err.clients_off'));
            }
            if (!ClientsRepository::canAccessClient($clientId) || ClientsRepository::find($clientId) === null) {
                throw new RuntimeException(t('messages.err.client'));
            }
        }
        Database::pdo()->prepare('UPDATE base_messages_contacts SET CLIENT_ID = ? WHERE ID = ? AND USER_ID = ?')
            ->execute([max(0, $clientId), $contactId, $userId]);
    }

    public static function saveGroup(int $userId, string $name, array $contactIds): int
    {
        $name = mb_substr(trim($name), 0, 190, 'UTF-8');
        if ($name === '') {
            throw new InvalidArgumentException(t('messages.err.group_name'));
        }
        Database::pdo()->prepare('INSERT INTO base_messages_groups (USER_ID, NAME, CREATED_AT) VALUES (?, ?, ?)')
            ->execute([$userId, $name, time()]);
        $groupId = (int)Database::pdo()->lastInsertId();
        foreach ($contactIds as $cid) {
            $cid = (int)$cid;
            if ($cid < 1 || self::find($userId, $cid) === null) {
                continue;
            }
            Database::pdo()->prepare(
                'INSERT IGNORE INTO base_messages_group_members (USER_ID, GROUP_ID, CONTACT_ID) VALUES (?, ?, ?)'
            )->execute([$userId, $groupId, $cid]);
        }
        return $groupId;
    }

    /** @return list<array<string,mixed>> */
    public static function groups(int $userId): array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_groups WHERE USER_ID = ? ORDER BY NAME');
        $st->execute([$userId]);
        $groups = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($groups as &$group) {
            $members = Database::pdo()->prepare(
                'SELECT c.ID, c.NAME FROM base_messages_group_members m
                 INNER JOIN base_messages_contacts c ON c.ID = m.CONTACT_ID AND c.USER_ID = m.USER_ID
                 WHERE m.USER_ID = ? AND m.GROUP_ID = ?
                 ORDER BY c.NAME, c.ID'
            );
            $members->execute([$userId, (int)$group['ID']]);
            $group['members'] = $members->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        unset($group);
        return $groups;
    }

    /**
     * Groups of contacts that share a phone or an email.
     *
     * @return list<list<array<string,mixed>>>
     */
    public static function duplicateGroups(int $userId): array
    {
        $rows = self::list($userId);
        $byPhone = [];
        $byEmail = [];
        foreach ($rows as $row) {
            $phone = self::digits((string)($row['PHONE'] ?? ''));
            if ($phone === '' && self::looksLikePhone((string)($row['NAME'] ?? ''))) {
                $phone = self::digits((string)$row['NAME']);
            }
            $email = self::email((string)($row['EMAIL'] ?? ''));
            if ($phone !== '') {
                $byPhone[$phone][] = $row;
            }
            if ($email !== '') {
                $byEmail[$email][] = $row;
            }
        }
        $out = [];
        $seen = [];
        foreach ([$byPhone, $byEmail] as $bucket) {
            foreach ($bucket as $group) {
                if (count($group) < 2) {
                    continue;
                }
                $ids = [];
                foreach ($group as $row) {
                    $ids[] = (int)$row['ID'];
                }
                sort($ids);
                $key = implode(',', $ids);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = $group;
            }
        }
        $tokens = [];
        $index = [];
        foreach ($rows as $i => $row) {
            $tokens[$i] = self::nameTokens((string)$row['NAME']);
            foreach ($tokens[$i] as $token) {
                $index[$token][] = $i;
            }
        }
        $used = [];
        foreach ($rows as $i => $row) {
            if (isset($used[$i])) {
                continue;
            }
            $candidates = [];
            foreach ($tokens[$i] as $token) {
                foreach ($index[$token] ?? [] as $j) {
                    if ($j > $i) {
                        $candidates[$j] = $j;
                    }
                }
            }
            $group = [$row];
            foreach ($candidates as $j) {
                if (isset($used[$j])) {
                    continue;
                }
                if (self::tokensOverlap($tokens[$i], $tokens[$j])) {
                    $group[] = $rows[$j];
                    $used[$j] = true;
                }
            }
            if (count($group) < 2) {
                continue;
            }
            $ids = [];
            foreach ($group as $item) {
                $ids[] = (int)$item['ID'];
            }
            sort($ids);
            $key = implode(',', $ids);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $used[$i] = true;
            $out[] = $group;
        }
        return $out;
    }

    /** Replace a phone-only contact name when a channel later shows a real name. */
    public static function repairPhoneNames(int $userId): int
    {
        $changed = 0;
        $dead = [];
        foreach (self::list($userId) as $contact) {
            $name = trim((string)$contact['NAME']);
            if (!self::looksLikePhone($name)) {
                continue;
            }
            $best = $name;
            foreach (self::links($userId, (int)$contact['ID']) as $link) {
                $chatTitle = trim((string)($link['CHAT_TITLE'] ?? ''));
                $best = self::preferName($best, $chatTitle);
                $phone = self::digits((string)($contact['PHONE'] ?? ''));
                if ($phone === '') {
                    $phone = self::digits($name);
                }
                if ($phone === '') {
                    continue;
                }
                $accountId = (int)$link['ACCOUNT_ID'];
                if (isset($dead[$accountId])) {
                    continue;
                }
                $account = MessagesRepository::account($userId, $accountId);
                if ($account === null) {
                    continue;
                }
                $payload = EventBus::emit('messages.provider.find', [
                    'provider' => (string)$account['PROVIDER'],
                    'account' => $account,
                    'query' => $phone,
                    'handled' => false,
                    'ok' => false,
                    'people' => [],
                    'error' => '',
                ]);
                if (empty($payload['ok'])) {
                    $dead[$accountId] = true;
                    continue;
                }
                foreach (is_array($payload['people'] ?? null) ? $payload['people'] : [] as $hit) {
                    if (!is_array($hit)) {
                        continue;
                    }
                    $best = self::preferName($best, trim((string)($hit['name'] ?? '')));
                }
            }
            if ($best !== '' && $best !== $name && !self::looksLikePhone($best)) {
                Database::pdo()->prepare('UPDATE base_messages_contacts SET NAME = ? WHERE ID = ? AND USER_ID = ?')
                    ->execute([mb_substr($best, 0, 190, 'UTF-8'), (int)$contact['ID'], $userId]);
                $changed++;
            }
        }
        return $changed;
    }

    /** @return list<array{label:string,href:string,kind:string}> */
    public static function crmActions(int $userId, array $clientIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        if ($ids === [] || !MessagesRepository::ready()) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            "SELECT ID, NAME FROM base_messages_contacts WHERE USER_ID = ? AND CLIENT_ID IN ($ph) ORDER BY ID"
        );
        $st->execute(array_merge([$userId], $ids));
        $actions = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $channels = [];
            foreach (self::links($userId, (int)$row['ID']) as $link) {
                $channels[] = MessagesUi::channelLabel((string)$link['PROVIDER']);
            }
            $label = t('messages.crm.open', ['name' => (string)$row['NAME']]);
            if ($channels !== []) {
                $label .= ' · ' . implode(', ', array_values(array_unique($channels)));
            }
            $actions[] = [
                'label' => $label,
                'href' => '/messages/contact/' . (int)$row['ID'],
                'kind' => 'messages',
            ];
        }
        return $actions;
    }

    /**
     * Other contacts of this owner with the same phone or email.
     *
     * @return list<array<string,mixed>>
     */
    public static function duplicates(int $userId, int $contactId = 0): array
    {
        $rows = self::list($userId);
        $byPhone = [];
        $byEmail = [];
        foreach ($rows as $row) {
            $phone = self::digits((string)($row['PHONE'] ?? ''));
            $email = self::email((string)($row['EMAIL'] ?? ''));
            if ($phone !== '') {
                $byPhone[$phone][] = $row;
            }
            if ($email !== '') {
                $byEmail[$email][] = $row;
            }
        }
        $out = [];
        $seen = [];
        foreach ([$byPhone, $byEmail] as $groups) {
            foreach ($groups as $group) {
                if (count($group) < 2) {
                    continue;
                }
                foreach ($group as $row) {
                    $id = (int)$row['ID'];
                    if ($contactId > 0 && $id !== $contactId && !self::sharesIdentity($rows, $contactId, $row)) {
                        continue;
                    }
                    if (isset($seen[$id])) {
                        continue;
                    }
                    if ($contactId > 0 && $id === $contactId) {
                        continue;
                    }
                    $seen[$id] = true;
                    $out[] = $row;
                }
            }
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $other
     */
    private static function sharesIdentity(array $rows, int $contactId, array $other): bool
    {
        $self = null;
        foreach ($rows as $row) {
            if ((int)$row['ID'] === $contactId) {
                $self = $row;
                break;
            }
        }
        if ($self === null) {
            return false;
        }
        $phone = self::digits((string)($self['PHONE'] ?? ''));
        $email = self::email((string)($self['EMAIL'] ?? ''));
        return ($phone !== '' && $phone === self::digits((string)($other['PHONE'] ?? '')))
            || ($email !== '' && $email === self::email((string)($other['EMAIL'] ?? '')));
    }

    /**
     * @return list<array{id:int,name:string,tel:string}>
     */
    public static function clientChoices(string $query): array
    {
        $query = trim($query);
        if ($query === '' || !ModuleManager::isEnabled('clients') || !class_exists('ClientsRepository', false)) {
            return [];
        }
        $found = ClientsRepository::list(['q' => $query, 'limit' => 20]);
        $out = [];
        foreach ($found['items'] as $row) {
            $id = (int)($row['id'] ?? $row['ID'] ?? 0);
            if ($id < 1 || !ClientsRepository::canAccessClient($id)) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'name' => (string)($row['name'] ?? $row['NAME'] ?? ''),
                'tel' => (string)($row['tel'] ?? $row['TEL'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Letters the current user can already read, matched by the contact email.
     * Nothing is copied into the message tables.
     *
     * @return list<array<string,mixed>>
     */
    public static function mailLines(int $userId, array $contact): array
    {
        $email = self::email((string)($contact['EMAIL'] ?? ''));
        if ($email === '' || $userId !== MessagesOwner::userId()) {
            return [];
        }
        if (!ModuleManager::isEnabled('mail')) {
            return [];
        }
        if (!class_exists('MailAccess', false)) {
            $mailAccess = base_path('modules/mail/lib/MailAccess.php');
            if (is_file($mailAccess)) {
                require_once $mailAccess;
            }
        }
        if (!class_exists('MailAccess', false) || !MailAccess::canInbox()) {
            return [];
        }
        if (!Database::tableExists('base_mail_messages')) {
            return [];
        }
        $ids = MailAccess::visibleEmployeeIds();
        if ($ids === []) {
            return [];
        }
        $sql = 'SELECT ID, FROM_ADDR, FROM_NAME, TO_ADDRS, SUBJECT, BODY_TEXT, RECEIVED_AT, EMPLOYEE_ID
                FROM base_mail_messages
                WHERE (FROM_ADDR LIKE ? OR TO_ADDRS LIKE ?)
                  AND EMPLOYEE_ID IN (' . implode(',', array_map('intval', $ids)) . ')';
        $args = ['%' . $email . '%', '%' . $email . '%'];
        $sql .= ' ORDER BY RECEIVED_AT DESC, ID DESC LIMIT 40';
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $from = strtolower((string)$row['FROM_ADDR']);
            $to = strtolower((string)$row['TO_ADDRS']);
            if (!str_contains($from, $email) && !str_contains($to, $email)) {
                continue;
            }
            $text = trim((string)($row['SUBJECT'] ?? ''));
            $body = trim((string)($row['BODY_TEXT'] ?? ''));
            if ($body !== '') {
                $text = $text !== '' ? $text . "\n" . $body : $body;
            }
            $out[] = [
                'ID' => 0,
                'CHAT_ID' => 0,
                'EXT_ID' => 'mail-' . (int)$row['ID'],
                'SENDER_NAME' => (string)($row['FROM_NAME'] !== '' ? $row['FROM_NAME'] : $row['FROM_ADDR']),
                'TEXT' => $text,
                'SENT_AT' => (int)$row['RECEIVED_AT'],
                'DIRECTION' => str_contains($from, $email) ? 'in' : 'out',
                'PROVIDER' => 'mail',
                'mail_id' => (int)$row['ID'],
            ];
        }
        return $out;
    }

    /**
     * @return array{created:int,updated:int,skipped:int}
     */
    public static function importFile(int $userId, string $path, string $filename): array
    {
        $raw = (string)file_get_contents($path);
        if ($raw === '') {
            throw new InvalidArgumentException(t('messages.err.import'));
        }
        $lower = strtolower($filename);
        $cards = str_contains($raw, 'BEGIN:VCARD') || str_ends_with($lower, '.vcf')
            ? self::parseVcard($raw)
            : self::parseCsv($raw);
        $created = 0;
        $updated = 0;
        $skipped = 0;
        foreach ($cards as $card) {
            $name = self::cleanTitle((string)($card['name'] ?? ''));
            $phone = self::digits((string)($card['phone'] ?? ''));
            $email = self::email((string)($card['email'] ?? ''));
            if ($name === '' && $phone === '' && $email === '') {
                $skipped++;
                continue;
            }
            if ($name === '') {
                $name = $phone !== '' ? $phone : $email;
            }
            $existing = self::matchFor($userId, $name, $phone, $email);
            if (is_array($existing)) {
                $nextPhone = self::digits((string)($existing['PHONE'] ?? ''));
                $nextEmail = self::email((string)($existing['EMAIL'] ?? ''));
                self::save(
                    $userId,
                    (int)$existing['ID'],
                    self::preferName((string)$existing['NAME'], $name),
                    (string)($existing['NOTE'] ?? ''),
                    $nextPhone !== '' ? $nextPhone : $phone,
                    $nextEmail !== '' ? $nextEmail : $email
                );
                $updated++;
                continue;
            }
            self::save($userId, 0, $name, '', $phone, $email);
            $created++;
        }
        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * @return list<array{name:string,phone:string,email:string}>
     */
    private static function parseVcard(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $raw = preg_replace("/\n[ \t]/", '', $raw) ?? $raw;
        $cards = [];
        foreach (preg_split('/BEGIN:VCARD/i', $raw) ?: [] as $block) {
            if (!str_contains(strtoupper($block), 'END:VCARD')) {
                continue;
            }
            $name = '';
            $phone = '';
            $email = '';
            foreach (explode("\n", $block) as $line) {
                $line = trim($line);
                if (preg_match('/^(?:FN|N)[;:]/i', $line) === 1 && $name === '') {
                    $value = trim((string)substr($line, (int)strpos($line, ':') + 1));
                    if (str_starts_with(strtoupper($line), 'N')) {
                        $parts = array_values(array_filter(array_map('trim', explode(';', $value))));
                        $value = trim(implode(' ', array_reverse($parts)));
                    }
                    $name = $value;
                } elseif (preg_match('/^TEL/i', $line) === 1 && $phone === '') {
                    $phone = trim((string)substr($line, (int)strpos($line, ':') + 1));
                } elseif (preg_match('/^EMAIL/i', $line) === 1 && $email === '') {
                    $email = trim((string)substr($line, (int)strpos($line, ':') + 1));
                }
            }
            $cards[] = ['name' => $name, 'phone' => $phone, 'email' => $email];
        }
        return $cards;
    }

    /**
     * @return list<array{name:string,phone:string,email:string}>
     */
    private static function parseCsv(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $lines = array_values(array_filter(explode("\n", $raw), static fn(string $line): bool => trim($line) !== ''));
        if ($lines === []) {
            return [];
        }
        $delim = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
        $first = str_getcsv($lines[0], $delim);
        $map = ['name' => 0, 'phone' => 1, 'email' => 2];
        $start = 0;
        $header = array_map(static fn($v): string => mb_strtolower(trim((string)$v), 'UTF-8'), $first);
        $joined = implode(' ', $header);
        $nameRe = '/' . I18n::wordsRe('messages.words.csv_name') . '/iu';
        $phoneRe = '/' . I18n::wordsRe('messages.words.csv_phone') . '/iu';
        $emailRe = '/' . I18n::wordsRe('messages.words.csv_email') . '/iu';
        if (preg_match($nameRe, $joined) === 1 || preg_match($phoneRe, $joined) === 1 || preg_match($emailRe, $joined) === 1) {
            $start = 1;
            foreach ($header as $i => $col) {
                if (preg_match($nameRe, $col) === 1) {
                    $map['name'] = $i;
                } elseif (preg_match($phoneRe, $col) === 1) {
                    $map['phone'] = $i;
                } elseif (preg_match($emailRe, $col) === 1) {
                    $map['email'] = $i;
                }
            }
        }
        $cards = [];
        for ($i = $start, $n = count($lines); $i < $n; $i++) {
            $cols = str_getcsv($lines[$i], $delim);
            $cards[] = [
                'name' => (string)($cols[$map['name']] ?? ''),
                'phone' => (string)($cols[$map['phone']] ?? ''),
                'email' => (string)($cols[$map['email']] ?? ''),
            ];
        }
        return $cards;
    }

    /** Delete every personal contact of this owner. Chats stay and lose the contact link. */
    public static function deleteAll(int $userId): int
    {
        $pdo = Database::pdo();
        $count = $pdo->prepare('SELECT COUNT(*) FROM base_messages_contacts WHERE USER_ID = ?');
        $count->execute([$userId]);
        $done = (int)$count->fetchColumn();
        if (Database::columnExists('base_messages_chats', 'CONTACT_MANUAL')) {
            $pdo->prepare('UPDATE base_messages_chats SET CONTACT_ID = 0, CONTACT_MANUAL = 0 WHERE USER_ID = ?')->execute([$userId]);
        } else {
            $pdo->prepare('UPDATE base_messages_chats SET CONTACT_ID = 0 WHERE USER_ID = ?')->execute([$userId]);
        }
        $pdo->prepare('DELETE FROM base_messages_contact_links WHERE USER_ID = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM base_messages_group_members WHERE USER_ID = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM base_messages_contacts WHERE USER_ID = ?')->execute([$userId]);
        return $done;
    }

    public static function wipeOwner(int $userId): void
    {
        foreach (MessagesRepository::accounts($userId) as $account) {
            MessagesPolicy::dropAccountChats($userId, (int)$account['ID']);
            $fresh = MessagesRepository::account($userId, (int)$account['ID']);
            if ($fresh !== null) {
                MessagesPolicy::push($fresh);
            }
        }
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_messages_group_members WHERE USER_ID = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM base_messages_groups WHERE USER_ID = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM base_messages_contact_links WHERE USER_ID = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM base_messages_contacts WHERE USER_ID = ?')->execute([$userId]);
    }
}
