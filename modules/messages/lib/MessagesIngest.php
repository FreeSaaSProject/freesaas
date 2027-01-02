<?php
declare(strict_types=1);

/**
 * Applies provider-neutral chat and message events.
 * Historical import does not raise unread and does not mark the source chat read.
 */
final class MessagesIngest
{
    /**
     * @param array<string,mixed> $account
     * @param list<array<string,mixed>> $chats
     * @return array{chats:int,messages:int,duplicates:int}
     */
    public static function applyChats(array $account, array $chats, bool $historical, bool $connecting = false): array
    {
        $fresh = MessagesRepository::account((int)$account['USER_ID'], (int)$account['ID']);
        if (is_array($fresh)) {
            $account = $fresh;
        }
        $userId = (int)$account['USER_ID'];
        $accountId = (int)$account['ID'];
        $chatN = 0;
        $msgN = 0;
        $dup = 0;
        $pendingWakes = [];
        foreach ($chats as $chat) {
            if (!is_array($chat)) {
                continue;
            }
            if (!MessagesPolicy::accepts($account, $chat, $connecting)) {
                continue;
            }
            $saved = self::upsertChat($account, $chat);
            if ($connecting) {
                MessagesPolicy::markConnected($userId, (int)$saved['ID']);
                $saved['CONNECTED'] = 1;
            }
            $chatN++;
            $messages = is_array($chat['messages'] ?? null) ? $chat['messages'] : [];
            if ((string)($account['PROVIDER'] ?? '') === 'instagram') {
                $messages = self::dropInstagramChrome((string)$saved['TITLE'], $messages);
            }
            if ((string)($account['PROVIDER'] ?? '') === 'whatsapp') {
                $messages = self::fillWhatsappWhen($messages, $historical);
            }
            foreach ($messages as $message) {
                if (!is_array($message)) {
                    continue;
                }
                $res = self::upsertMessage($account, $saved, $message, $historical);
                if ($res === 'inserted') {
                    $msgN++;
                    if (!$historical) {
                        MessagesTriggers::noteLive($pendingWakes, $account, $saved, $message);
                    }
                } elseif ($res === 'duplicate') {
                    $dup++;
                }
            }
            if ($historical) {
                self::restampChat($userId, (int)$saved['ID']);
            }
            if (isset($chat['cursor'])) {
                self::saveCursor($userId, $accountId, (string)$saved['EXT_ID'], (string)$chat['cursor'], (string)($chat['phase'] ?? 'recent'));
            }
            self::refreshBounds($userId, (int)$saved['ID']);
        }
        if (!$historical) {
            MessagesTriggers::flush($userId, $pendingWakes);
        }
        return ['chats' => $chatN, 'messages' => $msgN, 'duplicates' => $dup];
    }

    /**
     * @param array<string,mixed> $account
     * @param array<string,mixed> $chat
     * @return array<string,mixed>
     */
    public static function upsertChat(array $account, array $chat): array
    {
        $userId = (int)$account['USER_ID'];
        $accountId = (int)$account['ID'];
        $ext = trim((string)($chat['ext_id'] ?? ''));
        if ($ext === '') {
            throw new InvalidArgumentException(t('messages.err.chat'));
        }
        $kind = (string)($chat['kind'] ?? 'direct');
        if (!in_array($kind, ['direct', 'group', 'bot', 'channel'], true)) {
            $kind = 'direct';
        }
        $caps = self::capsFor($kind, is_array($chat['caps'] ?? null) ? $chat['caps'] : []);
        $title = mb_substr(MessagesContacts::cleanTitle((string)($chat['title'] ?? $ext)), 0, 190, 'UTF-8');
        $existing = MessagesRepository::chatByExt($accountId, $ext);
        $previousTitle = is_array($existing) ? trim((string)$existing['TITLE']) : '';
        if (is_array($existing) && ($title === '' || $title === $ext)) {
            $kept = trim((string)$existing['TITLE']);
            if ($kept !== '' && $kept !== $ext) {
                $title = $kept;
            }
        }
        if ($title === '') {
            $title = $ext;
        }
        $now = time();
        if ($existing === null) {
            Database::pdo()->prepare(
                'INSERT INTO base_messages_chats
                    (USER_ID, ACCOUNT_ID, EXT_ID, KIND, TITLE, CAPS_JSON, UNREAD, LAST_AT, LAST_PREVIEW, HISTORY_FROM, HISTORY_TO, HISTORY_GAP, CONTACT_ID, CONNECTED, CREATED_AT)
                 VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?, 0, 0, ?, 0, 1, ?)'
            )->execute([
                $userId, $accountId, $ext, $kind, $title, json_encode($caps, JSON_UNESCAPED_UNICODE),
                '', !empty($chat['history_gap']) ? 1 : 0, $now,
            ]);
            $existing = MessagesRepository::chatByExt($accountId, $ext);
        } else {
            Database::pdo()->prepare(
                'UPDATE base_messages_chats SET KIND = ?, TITLE = ?, CAPS_JSON = ?, HISTORY_GAP = ? WHERE ID = ? AND USER_ID = ?'
            )->execute([$kind, $title, json_encode($caps, JSON_UNESCAPED_UNICODE), !empty($chat['history_gap']) ? 1 : (int)$existing['HISTORY_GAP'], (int)$existing['ID'], $userId]);
            $existing = MessagesRepository::chat($userId, (int)$existing['ID']);
        }
        if (!is_array($existing)) {
            throw new RuntimeException(t('messages.err.chat'));
        }
        foreach (is_array($chat['participants'] ?? null) ? $chat['participants'] : [] as $person) {
            if (!is_array($person)) {
                continue;
            }
            self::upsertParticipant($userId, (int)$existing['ID'], $person);
        }
        if ($kind !== 'direct') {
            MessagesContacts::ensureForChat($userId, $account, $existing);
            $existing = MessagesRepository::chat($userId, (int)$existing['ID']) ?? $existing;
        }
        if ($kind === 'direct') {
            MessagesContacts::retargetDirectPeer($userId, $account, $existing, $ext);
            $existing = MessagesRepository::chat($userId, (int)$existing['ID']) ?? $existing;
            MessagesContacts::ensureForDirect($userId, $account, $existing);
            MessagesContacts::refreshNameFromChat($userId, $existing, $title, $previousTitle);
            $phone = trim((string)($chat['phone'] ?? ''));
            if ($phone === '') {
                foreach (is_array($chat['participants'] ?? null) ? $chat['participants'] : [] as $person) {
                    if (is_array($person) && empty($person['is_self']) && trim((string)($person['phone'] ?? '')) !== '') {
                        $phone = (string)$person['phone'];
                        break;
                    }
                }
            }
            $fresh = MessagesRepository::chat($userId, (int)$existing['ID']) ?? $existing;
            MessagesContacts::rememberPhone($userId, (int)($fresh['CONTACT_ID'] ?? 0), $phone);
            $fresh = MessagesRepository::chat($userId, (int)$existing['ID']) ?? $fresh;
            $matched = MessagesContacts::matchFor($userId, (string)($fresh['TITLE'] ?? $title), $phone, '');
            if (is_array($matched) && (int)$matched['ID'] !== (int)($fresh['CONTACT_ID'] ?? 0) && !MessagesContacts::contactManual($fresh)) {
                MessagesContacts::attachChat($userId, (int)$fresh['ID'], (int)$matched['ID']);
            }
            $existing = MessagesRepository::chat($userId, (int)$existing['ID']) ?? $existing;
        }
        if ($kind === 'direct' && $title !== '' && $title !== $ext) {
            Database::pdo()->prepare(
                'UPDATE base_messages_items SET SENDER_NAME = ? WHERE CHAT_ID = ? AND USER_ID = ? AND DIRECTION = ? AND (SENDER_NAME = ? OR SENDER_NAME = ? OR SENDER_NAME = ?)'
            )->execute([$title, (int)$existing['ID'], $userId, 'in', '', $ext, $previousTitle]);
        }
        return $existing;
    }

    /**
     * @param array<string,mixed> $account
     * @param array<string,mixed> $chat
     * @param array<string,mixed> $message
     * @return 'inserted'|'duplicate'|'updated'
     */
    public static function upsertMessage(array $account, array $chat, array $message, bool $historical): string
    {
        $userId = (int)$account['USER_ID'];
        $accountId = (int)$account['ID'];
        $chatId = (int)$chat['ID'];
        $ext = trim((string)($message['ext_id'] ?? ''));
        if ($ext === '') {
            return 'duplicate';
        }
        if (preg_match('/:[0-9a-f]{12}$/', $ext) === 1 && trim((string)($message['pre'] ?? '')) === '') {
            return 'duplicate';
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_messages_items WHERE ACCOUNT_ID = ? AND CHAT_ID = ? AND EXT_ID = ? LIMIT 1'
        );
        $st->execute([$accountId, $chatId, $ext]);
        $existingId = (int)$st->fetchColumn();
        $text = self::storedText($message);
        if ($text === '' && is_array($message['attachments'] ?? null) && $message['attachments'] !== []) {
            $text = '[attachment]';
        }
        $forward = self::forwardFields($message);
        $sentAt = (int)($message['sent_at'] ?? 0);
        if ($sentAt > 1000000000000) {
            $sentAt = intdiv($sentAt, 1000);
        }
        $parsed = self::parsePrePlain((string)($message['pre'] ?? ''));
        if ($parsed < 1) {
            $parsed = self::parseWhen((string)($message['when'] ?? ''));
        }
        if ($parsed > 0) {
            $sentAt = $parsed;
        }
        if ($sentAt < 1) {
            $provider = (string)($account['PROVIDER'] ?? '');
            $sentAt = ($historical && ($provider === 'instagram' || $provider === 'whatsapp')) ? 0 : time();
        }
        $guessedNow = (int)($message['sent_at'] ?? 0) < 1 && $parsed < 1;
        $direction = ((string)($message['direction'] ?? '')) === 'out' || !empty($message['outgoing']) ? 'out' : 'in';
        $deleted = !empty($message['deleted']) ? 1 : 0;
        $edited = !empty($message['edited']) ? 1 : 0;
        if ($existingId < 1) {
            $existingId = self::matchLooseMessage($accountId, $chatId, $ext, $text);
        }
        if ($existingId > 0) {
            $keep = Database::pdo()->prepare('SELECT EXT_ID, SENT_AT FROM base_messages_items WHERE ID = ? AND USER_ID = ? LIMIT 1');
            $keep->execute([$existingId, $userId]);
            $prev = $keep->fetch(PDO::FETCH_ASSOC) ?: [];
            $keepExt = (string)($prev['EXT_ID'] ?? $ext);
            if ($keepExt === '' || self::weakExtId($keepExt) || !self::weakExtId($ext)) {
                $keepExt = $ext;
            }
            $prevAt = (int)($prev['SENT_AT'] ?? 0);
            $instagramGuess = (string)($account['PROVIDER'] ?? '') === 'instagram'
                && $parsed < 1
                && $prevAt > 0
                && abs($prevAt - time()) > 120
                && abs($sentAt - time()) < 180;
            if ($instagramGuess || ($guessedNow && $prevAt > 0)) {
                $sentAt = $prevAt;
            } elseif ($parsed < 1 && $prevAt > 0 && abs($prevAt - $sentAt) < 120) {
                $sentAt = $prevAt;
            }
            $senderName = mb_substr(trim((string)($message['sender_name'] ?? '')), 0, 190, 'UTF-8');
            if ($senderName === '') {
                Database::pdo()->prepare(
                    'UPDATE base_messages_items SET EXT_ID = ?, TEXT = ?, SENT_AT = ?, DIRECTION = ?, EDITED = ?, DELETED = ? WHERE ID = ? AND USER_ID = ?'
                )->execute([$keepExt, $text, $sentAt > 0 ? $sentAt : time(), $direction, $edited, $deleted, $existingId, $userId]);
            } else {
                Database::pdo()->prepare(
                    'UPDATE base_messages_items SET EXT_ID = ?, TEXT = ?, SENT_AT = ?, DIRECTION = ?, EDITED = ?, DELETED = ?, SENDER_NAME = ? WHERE ID = ? AND USER_ID = ?'
                )->execute([$keepExt, $text, $sentAt > 0 ? $sentAt : time(), $direction, $edited, $deleted, $senderName, $existingId, $userId]);
            }
            self::storeForward($userId, $existingId, $forward);
            self::applyReactions($userId, $existingId, is_array($message['reactions'] ?? null) ? $message['reactions'] : []);
            MessagesPhotos::apply($userId, $existingId, is_array($message['attachments'] ?? null) ? $message['attachments'] : []);
            return ($edited || $deleted) ? 'updated' : 'duplicate';
        }
        Database::pdo()->prepare(
            'INSERT INTO base_messages_items
                (USER_ID, ACCOUNT_ID, CHAT_ID, EXT_ID, SENDER_EXT, SENDER_NAME, DIRECTION, TEXT, SENT_AT, REPLY_TO, EDITED, DELETED, CLIENT_CID, IMPORT_BATCH)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $userId,
            $accountId,
            $chatId,
            $ext,
            mb_substr((string)($message['sender_ext'] ?? ''), 0, 128, 'UTF-8'),
            mb_substr((string)($message['sender_name'] ?? ''), 0, 190, 'UTF-8'),
            $direction,
            $text,
            $sentAt,
            mb_substr((string)($message['reply_to'] ?? ''), 0, 128, 'UTF-8'),
            $edited,
            $deleted,
            mb_substr((string)($message['client_cid'] ?? ''), 0, 64, 'UTF-8'),
            $historical ? 1 : 0,
        ]);
        $messageId = (int)Database::pdo()->lastInsertId();
        self::applyReactions($userId, $messageId, is_array($message['reactions'] ?? null) ? $message['reactions'] : []);
        MessagesPhotos::apply($userId, $messageId, is_array($message['attachments'] ?? null) ? $message['attachments'] : []);
        self::storeForward($userId, $messageId, $forward);
        $previewSrc = trim($text) !== '' ? self::plainText($text) : (string)($message['attachments'][0]['name'] ?? '');
        $preview = mb_substr($previewSrc, 0, 255, 'UTF-8');
        $unreadSql = (!$historical && $direction === 'in' && $deleted === 0) ? ', UNREAD = UNREAD + 1' : '';
        Database::pdo()->prepare(
            "UPDATE base_messages_chats SET LAST_AT = GREATEST(LAST_AT, ?), LAST_PREVIEW = IF(? >= LAST_AT, ?, LAST_PREVIEW){$unreadSql}
             WHERE ID = ? AND USER_ID = ?"
        )->execute([$sentAt, $sentAt, $preview, $chatId, $userId]);
        $cid = trim((string)($message['client_cid'] ?? ''));
        if ($direction === 'out' && $cid !== '') {
            MessagesOutbox::reconcile($userId, $cid, $ext);
        } elseif ($direction === 'out') {
            MessagesOutbox::reconcileOutgoing($userId, $chatId, $text, $ext, $sentAt);
        }
        return 'inserted';
    }

    /** @param array<string,mixed> $person */
    private static function upsertParticipant(int $userId, int $chatId, array $person): void
    {
        $ext = trim((string)($person['ext_id'] ?? ''));
        if ($ext === '') {
            return;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_messages_participants (USER_ID, CHAT_ID, EXT_ID, NAME, IS_SELF)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE NAME = VALUES(NAME), IS_SELF = VALUES(IS_SELF)'
        )->execute([
            $userId,
            $chatId,
            mb_substr($ext, 0, 128, 'UTF-8'),
            mb_substr((string)($person['name'] ?? $ext), 0, 190, 'UTF-8'),
            !empty($person['is_self']) ? 1 : 0,
        ]);
    }

    /** @param list<mixed> $reactions */
    private static function applyReactions(int $userId, int $messageId, array $reactions): void
    {
        foreach ($reactions as $reaction) {
            if (!is_array($reaction)) {
                continue;
            }
            $emoji = mb_substr(trim((string)($reaction['emoji'] ?? '')), 0, 32, 'UTF-8');
            $actor = mb_substr(trim((string)($reaction['actor_ext'] ?? '')), 0, 128, 'UTF-8');
            if ($emoji === '' || $actor === '') {
                continue;
            }
            if (!empty($reaction['removed'])) {
                Database::pdo()->prepare(
                    'DELETE FROM base_messages_reactions WHERE MESSAGE_ID = ? AND ACTOR_EXT = ? AND EMOJI = ? AND USER_ID = ?'
                )->execute([$messageId, $actor, $emoji, $userId]);
                continue;
            }
            Database::pdo()->prepare(
                'INSERT INTO base_messages_reactions (USER_ID, MESSAGE_ID, ACTOR_EXT, EMOJI, UPDATED_AT)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE UPDATED_AT = VALUES(UPDATED_AT)'
            )->execute([$userId, $messageId, $actor, $emoji, time()]);
        }
    }

    public static function setHistoryGap(int $userId, int $chatId, bool $gap): void
    {
        Database::pdo()->prepare(
            'UPDATE base_messages_chats SET HISTORY_GAP = ? WHERE ID = ? AND USER_ID = ?'
        )->execute([$gap ? 1 : 0, $chatId, $userId]);
    }

    public static function saveCursor(int $userId, int $accountId, string $chatExt, string $cursor, string $phase): void
    {
        Database::pdo()->prepare(
            'INSERT INTO base_messages_sync (USER_ID, ACCOUNT_ID, CHAT_EXT, `CURSOR`, PHASE, UPDATED_AT)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE `CURSOR` = VALUES(`CURSOR`), PHASE = VALUES(PHASE), UPDATED_AT = VALUES(UPDATED_AT)'
        )->execute([$userId, $accountId, $chatExt, mb_substr($cursor, 0, 190, 'UTF-8'), mb_substr($phase, 0, 32, 'UTF-8'), time()]);
    }

    /** @return array<string,mixed>|null */
    public static function cursor(int $accountId, string $chatExt): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_sync WHERE ACCOUNT_ID = ? AND CHAT_EXT = ? LIMIT 1');
        $st->execute([$accountId, $chatExt]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private static function refreshBounds(int $userId, int $chatId): void
    {
        $st = Database::pdo()->prepare(
            'SELECT MIN(SENT_AT), MAX(SENT_AT) FROM base_messages_items WHERE CHAT_ID = ? AND USER_ID = ?'
        );
        $st->execute([$chatId, $userId]);
        $row = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
        Database::pdo()->prepare(
            'UPDATE base_messages_chats SET HISTORY_FROM = ?, HISTORY_TO = ? WHERE ID = ? AND USER_ID = ?'
        )->execute([(int)$row[0], (int)$row[1], $chatId, $userId]);
    }

    /**
     * @param array<string,mixed> $caps
     * @return array{history:int,send:int,reply:int,react:int,readonly:int}
     */
    public static function capsFor(string $kind, array $caps): array
    {
        $readonly = $kind === 'channel' || !empty($caps['readonly']);
        return [
            'history' => array_key_exists('history', $caps) ? (int)!empty($caps['history']) : 1,
            'send' => $readonly ? 0 : (array_key_exists('send', $caps) ? (int)!empty($caps['send']) : 1),
            'reply' => $readonly ? 0 : (array_key_exists('reply', $caps) ? (int)!empty($caps['reply']) : 1),
            'react' => array_key_exists('react', $caps) ? (int)!empty($caps['react']) : 1,
            'readonly' => $readonly ? 1 : 0,
        ];
    }

    /** @return array{history:int,send:int,reply:int,react:int,readonly:int} */
    public static function chatCaps(array $chat): array
    {
        $raw = json_decode((string)($chat['CAPS_JSON'] ?? ''), true);
        return self::capsFor((string)($chat['KIND'] ?? 'direct'), is_array($raw) ? $raw : []);
    }

    /**
     * @param array<string,mixed> $row
     * @return array{forwarded:int,forward_from:string}
     */
    public static function forwardFields(array $row): array
    {
        $from = trim((string)($row['forward_from'] ?? $row['forwardFrom'] ?? ''));
        $forwarded = !empty($row['forwarded']) || $from !== '' ? 1 : 0;
        return [
            'forwarded' => $forwarded,
            'forward_from' => mb_substr($from, 0, 190, 'UTF-8'),
        ];
    }

    /** @param array{forwarded:int,forward_from:string} $forward */
    private static function storeForward(int $userId, int $messageId, array $forward): void
    {
        if ($messageId < 1 || !Database::columnExists('base_messages_items', 'FORWARDED')) {
            return;
        }
        if ((int)$forward['forwarded'] !== 1 && (string)$forward['forward_from'] === '') {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_messages_items SET FORWARDED = ?, FORWARD_FROM = ? WHERE ID = ? AND USER_ID = ?'
        )->execute([(int)$forward['forwarded'], (string)$forward['forward_from'], $messageId, $userId]);
    }

    /** @param array<string,mixed> $message */
    public static function storedText(array $message): string
    {
        $html = trim((string)($message['html'] ?? ''));
        $plain = self::normalizePlain((string)($message['text'] ?? ''));
        if ($html !== '' && $html !== $plain && str_contains($html, '<')) {
            $clean = self::cleanMarkup(trim(html_sanitize($html)));
            if ($clean !== '') {
                return $clean;
            }
        }
        return $plain;
    }

    public static function normalizePlain(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = self::stripPrivateGlyphs($text);
        $text = preg_replace("/[ \t]+\n/u", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;
        $text = preg_replace('/\n\d{1,2}:\d{2}(?:\s*[AP]M)?$/u', '', $text) ?? $text;
        return trim($text);
    }

    public static function readableHtml(string $text): string
    {
        $clean = self::cleanMarkup($text);
        if (str_contains($clean, '<')) {
            $clean = self::tightenMarkupLines($clean);
            $clean = preg_replace("/\n/u", '<br>', $clean) ?? $clean;
        }
        return comment_html($clean);
    }

    public static function cleanMarkup(string $text): string
    {
        $text = self::stripPrivateGlyphs($text);
        if (!str_contains($text, '<') || !class_exists('DOMDocument')) {
            $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;
            return trim($text);
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="fs-msg-root">' . $text . '</div></body></html>';
        $ok = @$doc->loadHTML($wrapped, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $ok ? $doc->getElementById('fs-msg-root') : null;
        if (!$root instanceof DOMElement) {
            return trim($text);
        }
        $xpath = new DOMXPath($doc);
        $plainAll = strtolower((string)$root->textContent);
        foreach ($xpath->query('.//div|.//span|.//p', $root) ?: [] as $el) {
            if (!$el instanceof DOMElement || !$el->parentNode) {
                continue;
            }
            $plain = trim(preg_replace('/\s+/u', ' ', (string)$el->textContent) ?? '');
            $token = strtolower($plain);
            if (self::isFileBadge($token) && str_contains($plainAll, '.' . $token)) {
                $el->parentNode->removeChild($el);
                continue;
            }
            if (preg_match('/^\p{L}$/u', $plain) === 1) {
                $next = $el->nextSibling;
                while ($next && $next->nodeType === XML_TEXT_NODE && trim((string)$next->textContent) === '') {
                    $next = $next->nextSibling;
                }
                if ($next instanceof DOMElement && strtolower($next->tagName) === 'a') {
                    $name = trim((string)$next->textContent);
                    if ($name !== '' && mb_stripos($name, $plain, 0, 'UTF-8') === 0) {
                        $el->parentNode->removeChild($el);
                    }
                }
            }
        }
        for ($pass = 0; $pass < 6; $pass++) {
            $removed = false;
            foreach ($xpath->query('.//div|.//span|.//p', $root) ?: [] as $el) {
                if (!$el instanceof DOMElement || !$el->parentNode) {
                    continue;
                }
                $plain = trim(preg_replace('/\s+/u', ' ', (string)$el->textContent) ?? '');
                if ($plain === '' && $el->getElementsByTagName('img')->length < 1 && $el->getElementsByTagName('a')->length < 1) {
                    $el->parentNode->removeChild($el);
                    $removed = true;
                }
            }
            if (!$removed) {
                break;
            }
        }
        $html = '';
        foreach ($root->childNodes as $child) {
            $html .= $doc->saveHTML($child);
        }
        $html = preg_replace('/(?:<br\s*\/?>\s*){3,}/iu', '<br><br>', $html) ?? $html;
        $html = preg_replace('/Forwarded from\s*(?:<br\s*\/?>)?\s*/iu', 'Forwarded from ', $html) ?? $html;
        return trim($html);
    }

    private static function tightenMarkupLines(string $html): string
    {
        $lines = preg_split("/\n/", $html);
        if (!is_array($lines)) {
            return $html;
        }
        $kept = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            if (trim($lines[$i]) !== '') {
                $kept[] = $lines[$i];
                continue;
            }
            $prev = self::neighborLine($lines, $i, -1);
            $next = self::neighborLine($lines, $i, 1);
            if (self::plainMarkupLine($prev) || self::plainMarkupLine($next)) {
                $kept[] = '';
            }
        }
        return implode("\n", $kept);
    }

    /** @param list<string> $lines */
    private static function neighborLine(array $lines, int $from, int $step): string
    {
        for ($i = $from + $step; $i >= 0 && $i < count($lines); $i += $step) {
            if (trim($lines[$i]) !== '') {
                return $lines[$i];
            }
        }
        return '';
    }

    private static function plainMarkupLine(string $line): bool
    {
        $line = trim($line);
        return $line !== '' && !str_contains($line, '<');
    }

    private static function isFileBadge(string $token): bool
    {
        return in_array($token, ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', '7z', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'mov', 'mp3', 'ogg', 'wav', 'txt', 'csv'], true);
    }

    private static function stripPrivateGlyphs(string $text): string
    {
        return preg_replace('/[\x{E000}-\x{F8FF}\x{F0000}-\x{FFFFD}\x{100000}-\x{10FFFD}]/u', '', $text) ?? $text;
    }

    /**
     * Instagram sometimes stores the profile header as the first thread rows.
     *
     * @param list<array<string,mixed>> $messages
     * @return list<array<string,mixed>>
     */
    public static function dropInstagramChrome(string $title, array $messages): array
    {
        $title = MessagesContacts::cleanTitle($title);
        $kept = [];
        $dropping = true;
        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            $text = trim(self::plainText((string)($message['text'] ?? '')));
            $username = preg_match('/^[A-Za-z0-9._]{6,}$/', $text) === 1;
            if ($dropping && ($text === '' || ($title !== '' && MessagesContacts::cleanTitle($text) === $title) || $username)) {
                continue;
            }
            $dropping = false;
            $kept[] = $message;
        }
        return $kept;
    }

    public static function plainText(string $stored): string
    {
        $spaced = preg_replace('/<[^>]+>/', ' ', $stored) ?? $stored;
        $plain = self::normalizePlain(html_entity_decode($spaced, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $plain = preg_replace('/\s+/u', ' ', $plain) ?? $plain;
        $plain = preg_replace('/\s+\d{1,2}:\d{2}(?:\s*[AP]M)?$/u', '', $plain) ?? $plain;
        return trim($plain);
    }

    public static function weakExtId(string $ext): bool
    {
        return str_starts_with($ext, 'dom-') || str_starts_with($ext, 'ig-') || (bool)preg_match('/:(?:[0-9]+|[0-9a-f]{12})$/', $ext);
    }

    /**
     * Voice notes and other bubbles without data-pre-plain-text keep a clock.
     * The day comes from the nearest dated neighbor in the same page.
     *
     * @param list<array<string,mixed>> $messages
     * @return list<array<string,mixed>>
     */
    private static function fillWhatsappWhen(array $messages, bool $historical): array
    {
        $parsed = [];
        foreach ($messages as $index => $message) {
            if (!is_array($message)) {
                $parsed[$index] = 0;
                continue;
            }
            $at = self::parsePrePlain((string)($message['pre'] ?? ''));
            if ($at < 1) {
                $at = self::parseWhen((string)($message['when'] ?? ''));
            }
            if ($at < 1) {
                $at = (int)($message['sent_at'] ?? 0);
            }
            $parsed[$index] = $at > 0 ? $at : 0;
        }
        $count = count($messages);
        for ($index = 0; $index < $count; $index++) {
            if (!is_array($messages[$index]) || ($parsed[$index] ?? 0) > 0) {
                continue;
            }
            $clock = self::bubbleClock($messages[$index]);
            $prevAt = 0;
            for ($back = $index - 1; $back >= 0; $back--) {
                if (($parsed[$back] ?? 0) > 0) {
                    $prevAt = (int)$parsed[$back];
                    break;
                }
            }
            $nextAt = 0;
            for ($fwd = $index + 1; $fwd < $count; $fwd++) {
                if (($parsed[$fwd] ?? 0) > 0) {
                    $nextAt = (int)$parsed[$fwd];
                    break;
                }
            }
            $placed = 0;
            if ($clock !== '') {
                $dayAt = $prevAt > 0 ? $prevAt : $nextAt;
                if ($dayAt > 0) {
                    $placed = self::stampOnDay($dayAt, $clock);
                    if ($prevAt > 0 && $placed + 60 < $prevAt) {
                        $placed = self::stampOnDay($prevAt + 86400, $clock);
                    }
                    if ($nextAt > 0 && $placed > $nextAt + 60) {
                        $placed = self::stampOnDay($nextAt - 86400, $clock);
                    }
                }
            } elseif ($historical && $prevAt > 0) {
                $placed = $prevAt + 1;
            }
            if ($placed > 0) {
                $messages[$index]['sent_at'] = $placed;
                $parsed[$index] = $placed;
            }
        }
        return $messages;
    }

    /** @param array<string,mixed> $message */
    private static function bubbleClock(array $message): string
    {
        $clock = trim((string)($message['clock'] ?? ''));
        if (preg_match('/^\d{1,2}:\d{2}$/', $clock) === 1) {
            return $clock;
        }
        $raw = (string)($message['text'] ?? '') . ' ' . strip_tags((string)($message['html'] ?? ''));
        if (preg_match_all('/\b(\d{1,2}):(\d{2})\b/', $raw, $hits, PREG_SET_ORDER) < 2) {
            return '';
        }
        $last = $hits[count($hits) - 1];
        return ((int)$last[1]) . ':' . $last[2];
    }

    private static function stampOnDay(int $dayAt, string $clock): int
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $clock, $hit)) {
            return 0;
        }
        $day = (new \DateTimeImmutable('@' . $dayAt))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $stamp = $day->setTime((int)$hit[1], (int)$hit[2], 0);
        return $stamp->getTimestamp();
    }

    public static function parsePrePlain(string $pre): int
    {
        if (!preg_match('/\[([^\]]+)\]/u', $pre, $m)) {
            return 0;
        }
        $raw = trim((string)$m[1]);
        foreach (['H:i, d.m.Y', 'H:i, j.n.Y', 'H:i, m/d/Y', 'H:i, n/j/Y', 'g:i A, m/d/Y', 'g:i A, n/j/Y'] as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat('!' . $fmt, $raw);
            if ($dt instanceof \DateTimeImmutable) {
                return $dt->getTimestamp();
            }
        }
        return 0;
    }

    public static function parseWhen(string $raw): int
    {
        $raw = trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw);
        if ($raw === '' || mb_strlen($raw, 'UTF-8') > 48) {
            return 0;
        }
        if (preg_match('/^\d{10,13}$/', $raw) === 1) {
            $n = (int)$raw;
            return $n > 20000000000 ? (int)floor($n / 1000) : $n;
        }
        $iso = strtotime($raw);
        if ($iso !== false && preg_match('/\d{4}/', $raw) === 1) {
            return $iso;
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'd.m.Y H:i', 'd.m.Y', 'j.n.Y', 'm/d/Y H:i', 'm/d/Y', 'M j, Y', 'F j, Y', 'j M Y', 'j F Y'] as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat('!' . $fmt, $raw);
            if ($dt instanceof \DateTimeImmutable) {
                return $dt->getTimestamp();
            }
        }
        return 0;
    }

    public static function restampChat(int $userId, int $chatId): void
    {
        $st = Database::pdo()->prepare(
            'SELECT SENT_AT, TEXT FROM base_messages_items WHERE USER_ID = ? AND CHAT_ID = ? AND DELETED = 0 ORDER BY SENT_AT DESC, ID DESC LIMIT 1'
        );
        $st->execute([$userId, $chatId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }
        $sentAt = (int)$row['SENT_AT'];
        $preview = mb_substr(self::plainText((string)($row['TEXT'] ?? '')), 0, 255, 'UTF-8');
        Database::pdo()->prepare(
            'UPDATE base_messages_chats SET LAST_AT = ?, LAST_PREVIEW = ? WHERE ID = ? AND USER_ID = ?'
        )->execute([$sentAt, $preview, $chatId, $userId]);
    }

    private static function matchLooseMessage(int $accountId, int $chatId, string $ext, string $text): int
    {
        $plain = self::plainText($text);
        if ($plain === '') {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID, EXT_ID, TEXT FROM base_messages_items WHERE ACCOUNT_ID = ? AND CHAT_ID = ? ORDER BY ID ASC'
        );
        $st->execute([$accountId, $chatId]);
        $weak = 0;
        $same = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (self::plainText((string)($row['TEXT'] ?? '')) !== $plain) {
                continue;
            }
            $rowExt = (string)($row['EXT_ID'] ?? '');
            if ($rowExt === $ext) {
                return (int)$row['ID'];
            }
            if (self::weakExtId($rowExt) && $weak === 0) {
                $weak = (int)$row['ID'];
            } elseif ($same === 0) {
                $same = (int)$row['ID'];
            }
        }
        if ($weak > 0) {
            return $weak;
        }
        if (self::weakExtId($ext)) {
            return $same;
        }
        return 0;
    }

    public static function collapseChat(int $userId, int $chatId): int
    {
        $st = Database::pdo()->prepare(
            'SELECT ID, EXT_ID, TEXT, SENT_AT FROM base_messages_items WHERE USER_ID = ? AND CHAT_ID = ? ORDER BY ID ASC'
        );
        $st->execute([$userId, $chatId]);
        $keep = [];
        $drop = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int)$row['ID'];
            $plain = self::plainText((string)($row['TEXT'] ?? ''));
            $clean = self::storedText(['text' => (string)($row['TEXT'] ?? ''), 'html' => str_contains((string)($row['TEXT'] ?? ''), '<') ? (string)$row['TEXT'] : '']);
            if ($clean !== (string)($row['TEXT'] ?? '')) {
                Database::pdo()->prepare('UPDATE base_messages_items SET TEXT = ? WHERE ID = ? AND USER_ID = ?')
                    ->execute([$clean, $id, $userId]);
            }
            if ($plain === '') {
                continue;
            }
            $ext = (string)$row['EXT_ID'];
            $sent = (int)$row['SENT_AT'];
            if (!isset($keep[$plain])) {
                $keep[$plain] = ['id' => $id, 'ext' => $ext, 'sent' => $sent];
                continue;
            }
            $prev = $keep[$plain];
            $sameMoment = $prev['sent'] === $sent || self::weakExtId($prev['ext']) || self::weakExtId($ext);
            if (!$sameMoment) {
                $keep[$plain . '#' . $id] = ['id' => $id, 'ext' => $ext, 'sent' => $sent];
                continue;
            }
            if (self::weakExtId($prev['ext']) && !self::weakExtId($ext)) {
                $drop[] = $prev['id'];
                $keep[$plain] = ['id' => $id, 'ext' => $ext, 'sent' => $sent];
            } else {
                $drop[] = $id;
            }
        }
        foreach ($drop as $id) {
            Database::pdo()->prepare('DELETE FROM base_messages_reactions WHERE MESSAGE_ID = ? AND USER_ID = ?')->execute([$id, $userId]);
            MessagesPhotos::dropMessages($userId, [$id]);
            Database::pdo()->prepare('DELETE FROM base_messages_attachments WHERE MESSAGE_ID = ? AND USER_ID = ?')->execute([$id, $userId]);
            Database::pdo()->prepare('DELETE FROM base_messages_items WHERE ID = ? AND USER_ID = ?')->execute([$id, $userId]);
        }
        if ($drop !== []) {
            self::refreshBounds($userId, $chatId);
        }
        return count($drop);
    }
}
