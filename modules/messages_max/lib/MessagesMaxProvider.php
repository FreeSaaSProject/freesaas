<?php
declare(strict_types=1);

/**
 * MAX adapter. Inbound messages arrive from the Mac with a device token.
 * Outbound sends are pushed to the edge host that runs the MAX client.
 */
final class MessagesMaxProvider
{
    public const SERVICE = 'messages';

    public static function register(): void
    {
        MessagesProviders::register('max', [
            'module' => 'messages_max',
            'label_key' => 'messages_max.module.name',
            'delivery' => 'edge',
            'capabilities' => ['history', 'send', 'reply', 'search', 'open'],
        ]);
    }

    /** @param mixed $payload @return mixed */
    public static function onSeed($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'max') {
            return $payload;
        }
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : null;
        if ($account === null) {
            return $payload;
        }
        Database::pdo()->prepare(
            'UPDATE base_messages_accounts SET STATUS = ?, UPDATED_AT = ? WHERE ID = ? AND USER_ID = ?'
        )->execute(['live', time(), (int)$account['ID'], (int)$account['USER_ID']]);
        $payload['handled'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onHistory($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'max') {
            return $payload;
        }
        $chat = is_array($payload['chat'] ?? null) ? $payload['chat'] : [];
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $payload['handled'] = true;
        $payload['ok'] = false;
        $payload['added'] = 0;
        $fromMs = (int)($payload['from_ms'] ?? 0);
        $limit = max(1, min(50, (int)($payload['limit'] ?? 30)));
        $r = self::job($account, [
            'op' => 'history',
            'chat_ext' => (string)($chat['EXT_ID'] ?? ''),
            'from_ms' => $fromMs,
            'limit' => $limit,
        ]);
        if (!$r['ok'] || empty($r['data']['ok'])) {
            $payload['error'] = (string)($r['data']['error'] ?? $r['error'] ?: 'history_failed');
            return $payload;
        }
        $rows = is_array($r['data']['messages'] ?? null) ? $r['data']['messages'] : [];
        $messages = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $text = trim((string)($row['text'] ?? ''));
            if ($text === '' && !empty($row['hasAttachment'])) {
                $text = '[attachment]';
            }
            if ($text === '') {
                continue;
            }
            $sent = (int)($row['time'] ?? 0);
            if ($sent > 1000000000000) {
                $sent = intdiv($sent, 1000);
            }
            $messages[] = [
                'ext_id' => (string)($row['messageId'] ?? ''),
                'sender_ext' => (string)($row['senderId'] ?? ''),
                'sender_name' => (string)($row['senderName'] ?? ''),
                'text' => $text,
                'sent_at' => $sent,
                'direction' => !empty($row['isOwnMessage']) ? 'out' : 'in',
                'attachments' => MessagesPhotos::fromWorker($row),
            ] + MessagesIngest::forwardFields($row);
        }
        $before = MessagesRepository::messageCount((int)$account['USER_ID'], (int)$chat['ID']);
        if ($messages !== []) {
            MessagesIngest::applyChats($account, [[
                'ext_id' => (string)$chat['EXT_ID'],
                'kind' => (string)$chat['KIND'],
                'title' => (string)$chat['TITLE'],
                'history_gap' => 1,
                'messages' => $messages,
            ]], true);
        }
        $after = MessagesRepository::messageCount((int)$account['USER_ID'], (int)$chat['ID']);
        $added = max(0, $after - $before);
        if ($added === 0 || count($rows) < $limit) {
            MessagesIngest::setHistoryGap((int)$account['USER_ID'], (int)$chat['ID'], false);
        }
        $payload['ok'] = true;
        $payload['added'] = $added;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onPhotos($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'max') {
            return $payload;
        }
        $chat = is_array($payload['chat'] ?? null) ? $payload['chat'] : [];
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $payload['handled'] = true;
        $payload['ok'] = false;
        $r = self::job($account, [
            'op' => 'history',
            'chat_ext' => (string)($chat['EXT_ID'] ?? ''),
            'from_ms' => (int)(microtime(true) * 1000),
            'limit' => 40,
            'latest' => 1,
            'skip_photos' => !empty($payload['skip_photos']) ? 1 : 0,
            'photo_offset' => max(0, (int)($payload['photo_offset'] ?? 0)),
            'photo_limit' => max(0, (int)($payload['photo_limit'] ?? 16)),
        ]);
        if (!$r['ok'] || empty($r['data']['ok'])) {
            $payload['error'] = (string)($r['data']['error'] ?? $r['error'] ?: 'history_failed');
            return $payload;
        }
        $payload['photo_total'] = (int)($r['data']['photo_total'] ?? 0);
        $payload['photo_taken'] = (int)($r['data']['photo_taken'] ?? 0);
        $messages = [];
        foreach (is_array($r['data']['messages'] ?? null) ? $r['data']['messages'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $text = trim((string)($row['text'] ?? ''));
            $attachments = MessagesPhotos::fromWorker($row);
            if ($text === '' && $attachments === [] && empty($row['hasAttachment'])) {
                continue;
            }
            if ($text === '' && (!empty($row['hasAttachment']) || $attachments !== [])) {
                $text = '[attachment]';
            }
            $sent = (int)($row['time'] ?? 0);
            if ($sent > 1000000000000) {
                $sent = intdiv($sent, 1000);
            }
            $messages[] = [
                'ext_id' => (string)($row['messageId'] ?? ''),
                'sender_ext' => (string)($row['senderId'] ?? ''),
                'sender_name' => (string)($row['senderName'] ?? ''),
                'text' => $text,
                'sent_at' => $sent,
                'direction' => !empty($row['isOwnMessage']) ? 'out' : 'in',
                'attachments' => $attachments,
            ] + MessagesIngest::forwardFields($row);
        }
        if ($messages !== []) {
            MessagesIngest::applyChats($account, [[
                'ext_id' => (string)$chat['EXT_ID'],
                'kind' => (string)$chat['KIND'],
                'title' => (string)$chat['TITLE'],
                'messages' => $messages,
            ]], true);
        }
        $payload['ok'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onNames($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'max') {
            return $payload;
        }
        $chat = is_array($payload['chat'] ?? null) ? $payload['chat'] : [];
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $payload['handled'] = true;
        $payload['ok'] = false;
        $payload['updated'] = 0;
        $r = self::job($account, [
            'op' => 'history',
            'chat_ext' => (string)($chat['EXT_ID'] ?? ''),
            'from_ms' => (int)(microtime(true) * 1000),
            'limit' => 50,
        ]);
        if (!$r['ok'] || empty($r['data']['ok'])) {
            $payload['error'] = (string)($r['data']['error'] ?? $r['error'] ?: 'history_failed');
            return $payload;
        }
        $rows = is_array($r['data']['messages'] ?? null) ? $r['data']['messages'] : [];
        $byExt = [];
        $bySender = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = mb_substr(trim((string)($row['senderName'] ?? '')), 0, 190, 'UTF-8');
            if ($name === '') {
                continue;
            }
            $ext = trim((string)($row['messageId'] ?? ''));
            if ($ext !== '') {
                $byExt[$ext] = $name;
            }
            $sender = trim((string)($row['senderId'] ?? ''));
            if ($sender !== '') {
                $bySender[$sender] = $name;
            }
        }
        $userId = (int)($account['USER_ID'] ?? 0);
        $chatId = (int)($chat['ID'] ?? 0);
        $updated = 0;
        if ($userId > 0 && $chatId > 0 && ($byExt !== [] || $bySender !== [])) {
            $st = Database::pdo()->prepare(
                'SELECT ID, EXT_ID, SENDER_EXT FROM base_messages_items
                 WHERE USER_ID = ? AND CHAT_ID = ? AND SENDER_NAME = ?'
            );
            $st->execute([$userId, $chatId, '']);
            $upd = Database::pdo()->prepare(
                'UPDATE base_messages_items SET SENDER_NAME = ? WHERE ID = ? AND USER_ID = ? AND SENDER_NAME = ?'
            );
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $item) {
                $name = $byExt[(string)$item['EXT_ID']] ?? ($bySender[(string)$item['SENDER_EXT']] ?? '');
                if ($name === '') {
                    continue;
                }
                $upd->execute([$name, (int)$item['ID'], $userId, '']);
                $updated += $upd->rowCount();
            }
        }
        $payload['ok'] = true;
        $payload['updated'] = $updated;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onFind($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'max') {
            return $payload;
        }
        $payload['handled'] = true;
        $payload['ok'] = false;
        $payload['people'] = [];
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $live = self::slotState($account);
        if ($live !== [] && array_key_exists('session_ready', $live) && empty($live['session_ready'])) {
            $payload['error'] = 'not_signed_in';
            return $payload;
        }
        $r = self::job($account, [
            'op' => 'search',
            'query' => (string)($payload['query'] ?? ''),
        ]);
        if (!$r['ok'] || empty($r['data']['ok'])) {
            $payload['error'] = (string)($r['data']['error'] ?? $r['error'] ?: 'search_failed');
            return $payload;
        }
        $people = [];
        foreach (is_array($r['data']['people'] ?? null) ? $r['data']['people'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $peer = trim((string)($row['peer_ext'] ?? ''));
            if ($peer === '') {
                continue;
            }
            $kind = (string)($row['kind'] ?? 'direct');
            $people[] = [
                'peer_ext' => $peer,
                'name' => trim((string)($row['name'] ?? '')),
                'phone' => trim((string)($row['phone'] ?? '')),
                'chat_ext' => trim((string)($row['chat_ext'] ?? '')),
                'kind' => in_array($kind, ['direct', 'group', 'bot', 'channel'], true) ? $kind : 'direct',
            ];
        }
        $payload['ok'] = true;
        $payload['people'] = $people;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onOpen($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'max') {
            return $payload;
        }
        $payload['handled'] = true;
        $payload['ok'] = false;
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $r = self::job($account, [
            'op' => 'open',
            'peer_ext' => (string)($payload['peer_ext'] ?? ''),
            'chat_ext' => (string)($payload['chat_ext'] ?? ''),
            'kind' => (string)($payload['kind'] ?? 'direct'),
        ]);
        if (!$r['ok'] || empty($r['data']['ok'])) {
            $payload['error'] = (string)($r['data']['error'] ?? $r['error'] ?: 'open_failed');
            return $payload;
        }
        $payload['ok'] = true;
        $payload['chat_ext'] = trim((string)($r['data']['chat_ext'] ?? ''));
        $payload['title'] = trim((string)($r['data']['title'] ?? ''));
        $payload['messages'] = is_array($r['data']['messages'] ?? null) ? $r['data']['messages'] : [];
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onPolicy($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'max') {
            return $payload;
        }
        $payload['handled'] = true;
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $r = self::job($account, [
            'op' => 'policy',
            'mode' => (string)($payload['mode'] ?? 'all'),
            'chats' => is_array($payload['chats'] ?? null) ? array_values($payload['chats']) : [],
        ]);
        $payload['ok'] = !empty($r['ok']) && !empty($r['data']['ok']);
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onSend($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'max') {
            return $payload;
        }
        $chat = is_array($payload['chat'] ?? null) ? $payload['chat'] : [];
        $row = is_array($payload['outbox'] ?? null) ? $payload['outbox'] : [];
        $payload['handled'] = true;
        $payload['ok'] = false;
        $payload['provider_msg_id'] = '';
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $r = self::job($account, [
            'op' => 'send',
            'chat_ext' => (string)($chat['EXT_ID'] ?? ''),
            'text' => (string)($row['TEXT'] ?? ''),
            'reply_to' => (string)($row['REPLY_TO'] ?? ''),
            'op_id' => (string)($row['OP_ID'] ?? ''),
        ], true);
        if (!$r['ok'] || empty($r['data']['ok'])) {
            $payload['error'] = (string)($r['data']['error'] ?? $r['error'] ?: 'send_failed');
            return $payload;
        }
        $msgId = trim((string)($r['data']['provider_msg_id'] ?? ''));
        if ($msgId === '') {
            $payload['error'] = 'unconfirmed';
            return $payload;
        }
        $payload['ok'] = true;
        $payload['provider_msg_id'] = $msgId;
        return $payload;
    }

    /** @return array<string,mixed>|null */
    public static function host(): ?array
    {
        if (!class_exists('EdgeHosts', false) || !EdgeHosts::available()) {
            return null;
        }
        $hosts = EdgeHosts::forService(self::SERVICE);
        return $hosts[0] ?? null;
    }

    /**
     * Windows currently reported by hosts with the MAX client.
     *
     * @return list<array{host_id:int,host_name:string,slot:string,label:string}>
     */
    public static function slotChoices(): array
    {
        if (!class_exists('EdgeHosts', false) || !EdgeHosts::available()) {
            return [];
        }
        $out = [];
        foreach (EdgeHosts::forService(self::SERVICE) as $host) {
            foreach (self::slotsOf(self::liveStatus($host)) as $slot) {
                $out[] = [
                    'host_id' => (int)$host['ID'],
                    'host_name' => (string)$host['NAME'],
                    'slot' => (string)$slot['id'],
                    'label' => (string)$slot['label'],
                ];
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $account
     * @param array<string,mixed> $body
     * @return array{ok:bool,data:array<string,mixed>,error:string}
     */
    private static function job(array $account, array $body, bool $probe = false): array
    {
        $route = self::route($account);
        if (isset($route['error'])) {
            return ['ok' => false, 'data' => [], 'error' => (string)$route['error']];
        }
        $host = $route['host'];
        if ($probe && (int)($host['API_VERSION'] ?? 0) < 2) {
            EdgeHosts::probe($host);
            $host = EdgeHosts::find((int)$host['ID']) ?? $host;
        }
        $path = EdgeHosts::path($host, self::SERVICE, '/jobs');
        if ($path === null) {
            return ['ok' => false, 'data' => [], 'error' => 'edge_path'];
        }
        if ((string)$route['slot'] !== '') {
            $body['slot'] = (string)$route['slot'];
        }
        $op = (string)($body['op'] ?? '');
        $timeout = in_array($op, ['history', 'open'], true) ? 100 : 35;
        $r = EdgeHostClient::call($host, 'POST', $path, $body, $timeout);
        return [
            'ok' => !empty($r['ok']),
            'data' => is_array($r['data'] ?? null) ? $r['data'] : [],
            'error' => (string)($r['error'] ?? ''),
        ];
    }

    /**
     * @param array<string,mixed> $account
     * @return array{host:array<string,mixed>,slot:string}|array{error:string}
     */
    private static function route(array $account): array
    {
        if (!class_exists('EdgeHosts', false) || !EdgeHosts::available()) {
            return ['error' => 'no_edge_host'];
        }
        $hostId = (int)($account['EDGE_HOST_ID'] ?? 0);
        $slot = strtolower(trim((string)($account['SLOT'] ?? '')));
        if ($hostId > 0) {
            $host = EdgeHosts::find($hostId);
            if ($host === null || (int)($host['ENABLED'] ?? 0) !== 1 || !EdgeHosts::serviceEnabled($host, self::SERVICE)) {
                return ['error' => 'no_edge_host'];
            }
            return ['host' => $host, 'slot' => $slot !== '' ? $slot : 'default'];
        }
        $hosts = EdgeHosts::forService(self::SERVICE);
        if ($hosts === []) {
            return ['error' => 'no_edge_host'];
        }
        if (count($hosts) > 1) {
            return ['error' => 'slot_unbound'];
        }
        $host = $hosts[0];
        $slots = self::slotsOf(self::liveStatus($host));
        if (count($slots) > 1) {
            return ['error' => 'slot_unbound'];
        }
        return ['host' => $host, 'slot' => $slots === [] ? '' : (string)$slots[0]['id']];
    }

    /**
     * @param array<string,mixed> $st
     * @return list<array{id:string,label:string}>
     */
    private static function slotsOf(array $st): array
    {
        $rows = [];
        foreach (is_array($st['slots'] ?? null) ? $st['slots'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = strtolower(trim((string)($row['id'] ?? '')));
            if ($id === '' || !preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $id)) {
                continue;
            }
            $label = trim((string)($row['label'] ?? ''));
            $rows[] = ['id' => $id, 'label' => $label !== '' ? $label : $id];
        }
        if ($rows === [] && $st !== []) {
            $rows[] = ['id' => 'default', 'label' => 'default'];
        }
        return $rows;
    }

    public static function edgeHostsSectionHtml(): string
    {
        $rows = [];
        foreach (EdgeHosts::all() as $host) {
            if (!EdgeHosts::serviceEnabled($host, self::SERVICE) && self::hostStatus($host) === []) {
                continue;
            }
            $st = self::liveStatus($host);
            $slots = is_array($st['slots'] ?? null) ? $st['slots'] : [];
            if ($slots === []) {
                $phase = (string)($st['phase'] ?? '');
                $rows[] = '<li><strong>' . e((string)$host['NAME']) . '</strong>: '
                    . e(self::phaseLabel($phase, $st))
                    . '</li>';
                continue;
            }
            $items = '';
            foreach ($slots as $slot) {
                if (!is_array($slot)) {
                    continue;
                }
                $label = trim((string)($slot['label'] ?? $slot['id'] ?? ''));
                $items .= '<li>' . e($label !== '' ? $label : (string)($slot['id'] ?? ''))
                    . ': ' . e(self::phaseLabel((string)($slot['phase'] ?? ''), $slot))
                    . '</li>';
            }
            $rows[] = '<li><strong>' . e((string)$host['NAME']) . '</strong><ul>' . $items . '</ul></li>';
        }
        if ($rows === []) {
            $body = '<p class="muted">' . te('messages_max.edge.none') . '</p>';
        } else {
            $body = '<ul>' . implode('', $rows) . '</ul>';
        }
        return '<section class="card"><h2>' . te('messages_max.edge.title') . '</h2>'
            . '<p class="muted">' . te('messages_max.edge.hint') . '</p>'
            . $body . '</section>';
    }

    /**
     * @param array<string,mixed> $account
     * @return array<string,mixed>
     */
    public static function slotState(array $account): array
    {
        $route = self::route($account);
        if (isset($route['error'])) {
            return [];
        }
        $st = self::liveStatus($route['host']);
        $slot = (string)$route['slot'];
        foreach (is_array($st['slots'] ?? null) ? $st['slots'] : [] as $row) {
            if (is_array($row) && (string)($row['id'] ?? '') === $slot) {
                return $row;
            }
        }
        return $st;
    }

    /** @param array<string,mixed> $host @return array<string,mixed> */
    private static function liveStatus(array $host): array
    {
        if ((int)($host['ENABLED'] ?? 0) !== 1) {
            return self::hostStatus($host);
        }
        $path = EdgeHosts::path($host, self::SERVICE, '/status');
        if ($path === null) {
            return self::hostStatus($host);
        }
        $r = EdgeHostClient::call($host, 'GET', $path, null, 8);
        if ($r['ok'] && is_array($r['data'])) {
            return $r['data'];
        }
        return self::hostStatus($host);
    }

    /** @param array<string,mixed> $host @return array<string,mixed> */
    private static function hostStatus(array $host): array
    {
        return EdgeHosts::lastStatus($host, self::SERVICE);
    }

    /** @param array<string,mixed> $st */
    private static function phaseLabel(string $phase, array $st): string
    {
        if (!empty($st['need_qr']) || $phase === 'need_qr') {
            return t('messages_max.edge.need_qr');
        }
        if (!empty($st['session_ready']) || $phase === 'ready') {
            $send = !empty($st['allow_send']) ? t('messages_max.edge.send_on') : t('messages_max.edge.send_off');
            return t('messages_max.edge.ready') . ' · ' . $send;
        }
        if ($phase === 'simulator') {
            return t('messages_max.edge.simulator');
        }
        if ($phase === '' && $st === []) {
            return t('messages_max.edge.down');
        }
        $detail = trim((string)($st['detail'] ?? $phase));
        return $detail !== '' ? $detail : t('messages_max.edge.down');
    }
}
