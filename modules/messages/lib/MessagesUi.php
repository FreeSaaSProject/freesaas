<?php
declare(strict_types=1);

/** List chrome for the personal inbox. */
final class MessagesUi
{
    public static function initials(string $title): string
    {
        $title = trim($title);
        if ($title === '') {
            return '?';
        }
        $parts = preg_split('/\s+/u', $title) ?: [];
        $letters = '';
        foreach ($parts as $part) {
            $ch = mb_substr($part, 0, 1, 'UTF-8');
            if ($ch === '') {
                continue;
            }
            $letters .= mb_strtoupper($ch, 'UTF-8');
            if (mb_strlen($letters, 'UTF-8') >= 2) {
                break;
            }
        }
        return $letters !== '' ? $letters : '?';
    }

    public static function tone(string $seed): int
    {
        return (int)(sprintf('%u', crc32($seed)) % 6);
    }

    public static function listTime(int $ts): string
    {
        if ($ts < 1) {
            return '';
        }
        if (date('Y-m-d', $ts) === date('Y-m-d')) {
            return date('H:i', $ts);
        }
        if (date('Y', $ts) === date('Y')) {
            return date('d.m', $ts);
        }
        return date('d.m.Y', $ts);
    }

    public static function clock(int $ts): string
    {
        return $ts > 0 ? date('H:i', $ts) : '';
    }

    public static function stamp(int $ts): string
    {
        if ($ts < 1) {
            return '';
        }
        if (date('Y-m-d', $ts) === date('Y-m-d')) {
            return date('H:i', $ts);
        }
        return self::listTime($ts) . ' ' . date('H:i', $ts);
    }

    public static function channelId(string $provider): string
    {
        $id = strtolower(trim($provider));
        return preg_match('/^[a-z0-9_]+$/', $id) === 1 ? $id : 'other';
    }

    public static function channelLabel(string $provider): string
    {
        $id = self::channelId($provider);
        $key = 'messages.channel.' . $id;
        $label = t($key);
        return $label !== $key ? $label : ($provider !== '' ? $provider : t('messages.channel.other'));
    }

    /**
     * Inbox and settings show the channel name. A custom title is added only when
     * the owner has more than one account of that channel.
     *
     * @param array<string,mixed> $account
     * @param list<array<string,mixed>> $accounts
     */
    public static function accountLabel(array $account, array $accounts = []): string
    {
        $provider = (string)($account['PROVIDER'] ?? '');
        $channel = self::channelLabel($provider);
        $same = 0;
        foreach ($accounts as $row) {
            if ((string)($row['PROVIDER'] ?? '') === $provider) {
                $same++;
            }
        }
        $title = trim((string)($account['TITLE'] ?? ''));
        if ($same > 1 && $title !== '' && strcasecmp($title, $channel) !== 0) {
            return $channel . ' · ' . $title;
        }
        return $channel;
    }

    public static function channelMark(string $provider): string
    {
        $id = self::channelId($provider);
        $label = self::channelLabel($provider);
        return '<span class="messages-mark messages-mark-' . e($id) . '" title="' . e($label) . '" aria-label="' . e($label) . '">'
            . self::channelSvg($id)
            . '</span>';
    }

    /**
     * One inbox row per merged person. Unmerged dialogs stay separate.
     *
     * @param list<array<string,mixed>> $chats
     * @return list<array<string,mixed>>
     */
    public static function inboxRows(int $userId, array $chats): array
    {
        $rows = [];
        $byContact = [];
        foreach ($chats as $chat) {
            $contactId = (int)($chat['CONTACT_ID'] ?? 0);
            $channel = [
                'provider' => (string)($chat['PROVIDER'] ?? ''),
                'label' => self::channelLabel((string)($chat['PROVIDER'] ?? '')),
                'account_id' => (int)($chat['ACCOUNT_ID'] ?? 0),
                'chat_id' => (int)$chat['ID'],
            ];
            if ((string)$chat['KIND'] === 'direct' && $contactId > 0 && isset($byContact[$contactId])) {
                $idx = $byContact[$contactId];
                $rows[$idx]['channels'][] = $channel;
                $rows[$idx]['unread'] += (int)$chat['UNREAD'];
                if ((int)$chat['LAST_AT'] >= (int)$rows[$idx]['last_at']) {
                    $rows[$idx]['last_at'] = (int)$chat['LAST_AT'];
                    $rows[$idx]['preview'] = MessagesIngest::plainText((string)$chat['LAST_PREVIEW']);
                    $rows[$idx]['chat_id'] = (int)$chat['ID'];
                }
                if (count($rows[$idx]['channels']) > 1) {
                    $rows[$idx]['href'] = '/messages/contact/' . $contactId;
                    $contact = MessagesContacts::find($userId, $contactId);
                    if (is_array($contact) && trim((string)$contact['NAME']) !== '') {
                        $rows[$idx]['title'] = (string)$contact['NAME'];
                    }
                }
                continue;
            }
            $row = [
                'href' => '/messages/chat/' . (int)$chat['ID'],
                'contact_id' => $contactId,
                'chat_id' => (int)$chat['ID'],
                'title' => (string)$chat['TITLE'],
                'preview' => MessagesIngest::plainText((string)$chat['LAST_PREVIEW']),
                'last_at' => (int)$chat['LAST_AT'],
                'unread' => (int)$chat['UNREAD'],
                'kind' => (string)$chat['KIND'],
                'channels' => [$channel],
            ];
            if ((string)$chat['KIND'] === 'direct' && $contactId > 0) {
                $byContact[$contactId] = count($rows);
            }
            $rows[] = $row;
        }
        usort($rows, static function (array $a, array $b): int {
            return ((int)$b['last_at'] <=> (int)$a['last_at']) ?: ((int)$b['chat_id'] <=> (int)$a['chat_id']);
        });
        return $rows;
    }

    private static function channelSvg(string $id): string
    {
        if ($id === 'max') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><rect width="24" height="24" rx="7" fill="#5B4DFF"/><path fill="#fff" d="M6.2 16.8V7.2h2.3l3.5 5.4 3.5-5.4h2.3v9.6h-2.2v-5.7l-3.1 4.8h-1.1L8.4 11.1v5.7z"/></svg>';
        }
        if ($id === 'telegram') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><rect width="24" height="24" rx="7" fill="#2AABEE"/><path fill="#fff" d="M17.7 7.1 6.9 11.3c-.7.3-.7.7-.1.9l2.8.9 1.1 3.3c.1.4.3.5.6.5.3 0 .4-.1.6-.3l1.5-1.5 3.1 2.3c.6.3 1 .2 1.1-.5l2-9.4c.2-.9-.3-1.3-1-1z"/></svg>';
        }
        if ($id === 'whatsapp') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><rect width="24" height="24" rx="7" fill="#25D366"/><path fill="#fff" d="M12 5.4A6.5 6.5 0 0 0 6.6 15l-.8 2.9 3-.8A6.5 6.5 0 1 0 12 5.4zm3.7 9.2c-.2.4-.9.8-1.3.8-.3 0-.8.1-2.6-.8-2.2-1.1-3.6-3.4-3.7-3.6-.1-.2-.9-1.2-.9-2.3s.6-1.6.8-1.8c.2-.2.4-.3.6-.3h.4c.1 0 .3 0 .5.4l.7 1.7c.1.2 0 .3-.1.5l-.3.4c-.1.1-.3.3-.1.5.1.3.7 1.1 1.4 1.8 1 .9 1.8 1.1 2 1.2.3.1.4.1.6-.1l.7-.8c.2-.2.3-.2.6-.1l1.6.8c.2.1.4.2.4.3 0 .2 0 .8-.3 1.2z"/></svg>';
        }
        if ($id === 'instagram') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><rect width="24" height="24" rx="7" fill="#E1306C"/><rect x="6" y="6" width="12" height="12" rx="4" fill="none" stroke="#fff" stroke-width="1.8"/><circle cx="12" cy="12" r="3.1" fill="none" stroke="#fff" stroke-width="1.8"/><circle cx="16.1" cy="7.9" r="1" fill="#fff"/></svg>';
        }
        if ($id === 'mail') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><rect width="24" height="24" rx="7" fill="#4B6B88"/><path fill="#fff" d="M5.5 8h13v8h-13zm1.4 1.2 5.1 3.4 5.1-3.4"/></svg>';
        }
        if ($id === 'sim') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><rect width="24" height="24" rx="7" fill="#5C6B7A"/><path fill="#fff" d="M7 8.2h10v1.8H7zm0 3.4h7v1.8H7zm0 3.4h8.5V17H7z"/></svg>';
        }
        return '<svg viewBox="0 0 24 24" aria-hidden="true"><rect width="24" height="24" rx="7" fill="#6B7280"/><path fill="#fff" d="M7.5 8h9v2h-9zm0 3.5h9v2h-9zm0 3.5h6v2h-6z"/></svg>';
    }
}
