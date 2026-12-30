<?php
declare(strict_types=1);

/**
 * Shared edge-host routing for a personal channel client.
 * A job goes to the account window. One unbound window is allowed only when the host has exactly one slot.
 */
class MessagesEdgeBridge
{
    public const SERVICE = '';
    public const PROVIDER = '';
    public const MODULE = '';
    public const LABEL_KEY = '';

    public static function registerProvider(): void
    {
        MessagesProviders::register(static::PROVIDER, [
            'module' => static::MODULE,
            'label_key' => static::LABEL_KEY,
            'delivery' => 'edge',
            'capabilities' => ['history', 'send', 'reply', 'search', 'open'],
        ]);
    }

    /** @param mixed $payload @return mixed */
    public static function onSeed($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== static::PROVIDER) {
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
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== static::PROVIDER) {
            return $payload;
        }
        $chat = is_array($payload['chat'] ?? null) ? $payload['chat'] : [];
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $payload['handled'] = true;
        $payload['ok'] = false;
        $payload['added'] = 0;
        $limit = max(1, min(50, (int)($payload['limit'] ?? 30)));
        $r = static::job($account, [
            'op' => 'history',
            'chat_ext' => (string)($chat['EXT_ID'] ?? ''),
            'from_ms' => (int)($payload['from_ms'] ?? 0),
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
            $html = trim((string)($row['html'] ?? ''));
            if ($text === '' && $html === '' && !empty($row['hasAttachment'])) {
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
        MessagesIngest::collapseChat((int)$account['USER_ID'], (int)$chat['ID']);
        $after = MessagesRepository::messageCount((int)$account['USER_ID'], (int)$chat['ID']);
        $added = max(0, $after - $before);
        // A repeated latest page is not the start. WhatsApp marks the start itself.
        if (!empty($r['data']['reached_start']) || ($rows === [] && $added === 0 && (string)($account['PROVIDER'] ?? '') === 'max')) {
            MessagesIngest::setHistoryGap((int)$account['USER_ID'], (int)$chat['ID'], false);
        } elseif ($added === 0 && $rows !== []) {
            MessagesIngest::setHistoryGap((int)$account['USER_ID'], (int)$chat['ID'], true);
        }
        $payload['ok'] = true;
        $payload['added'] = $added;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onPhotos($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== static::PROVIDER) {
            return $payload;
        }
        $chat = is_array($payload['chat'] ?? null) ? $payload['chat'] : [];
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $payload['handled'] = true;
        $payload['ok'] = false;
        $r = static::job($account, [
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
            if ($text === '' && !empty($row['hasAttachment'])) {
                $text = '[attachment]';
            }
            if ($text === '' && trim((string)($row['html'] ?? '')) === '' && MessagesPhotos::fromWorker($row) === []) {
                continue;
            }
            $messages[] = [
                'ext_id' => (string)($row['messageId'] ?? $row['ext_id'] ?? ''),
                'sender_ext' => (string)($row['senderId'] ?? $row['sender_ext'] ?? ''),
                'sender_name' => (string)($row['senderName'] ?? $row['sender_name'] ?? ''),
                'text' => $text !== '' ? $text : (string)($row['text'] ?? ''),
                'html' => (string)($row['html'] ?? ''),
                'pre' => (string)($row['pre'] ?? ''),
                'sent_at' => (static function (array $row): int {
                    $sent = (int)($row['time'] ?? $row['sent_at'] ?? 0);
                    return $sent > 1000000000000 ? intdiv($sent, 1000) : $sent;
                })($row),
                'direction' => !empty($row['isOwnMessage']) || ((string)($row['direction'] ?? '')) === 'out' ? 'out' : 'in',
                'attachments' => MessagesPhotos::fromWorker($row),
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
    public static function onFind($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== static::PROVIDER) {
            return $payload;
        }
        $payload['handled'] = true;
        $payload['ok'] = false;
        $payload['people'] = [];
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $live = static::slotState($account);
        if ($live !== [] && array_key_exists('session_ready', $live) && empty($live['session_ready'])) {
            $payload['error'] = 'not_signed_in';
            return $payload;
        }
        $r = static::job($account, [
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
            $person = [
                'peer_ext' => $peer,
                'name' => trim((string)($row['name'] ?? '')),
                'phone' => trim((string)($row['phone'] ?? '')),
                'username' => ltrim(trim((string)($row['username'] ?? '')), '@'),
                'chat_ext' => trim((string)($row['chat_ext'] ?? '')),
                'kind' => in_array($kind, ['direct', 'group', 'bot', 'channel'], true) ? $kind : 'direct',
            ];
            if (array_key_exists('dialog', $row)) {
                $person['dialog'] = !empty($row['dialog']);
            }
            $people[] = $person;
        }
        $payload['ok'] = true;
        $payload['people'] = $people;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onOpen($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== static::PROVIDER) {
            return $payload;
        }
        $payload['handled'] = true;
        $payload['ok'] = false;
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $r = static::job($account, [
            'op' => 'open',
            'peer_ext' => (string)($payload['peer_ext'] ?? ''),
            'chat_ext' => (string)($payload['chat_ext'] ?? ''),
            'kind' => (string)($payload['kind'] ?? 'direct'),
            'name' => (string)($payload['name'] ?? ''),
        ]);
        if (!$r['ok'] || empty($r['data']['ok'])) {
            $payload['error'] = (string)($r['data']['error'] ?? $r['error'] ?: 'open_failed');
            return $payload;
        }
        $payload['ok'] = true;
        $payload['chat_ext'] = trim((string)($r['data']['chat_ext'] ?? ''));
        $payload['title'] = trim((string)($r['data']['title'] ?? ''));
        $payload['phone'] = trim((string)($r['data']['phone'] ?? ''));
        $payload['messages'] = is_array($r['data']['messages'] ?? null) ? $r['data']['messages'] : [];
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onPolicy($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== static::PROVIDER) {
            return $payload;
        }
        $payload['handled'] = true;
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $r = static::job($account, [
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
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== static::PROVIDER) {
            return $payload;
        }
        $chat = is_array($payload['chat'] ?? null) ? $payload['chat'] : [];
        $row = is_array($payload['outbox'] ?? null) ? $payload['outbox'] : [];
        $payload['handled'] = true;
        $payload['ok'] = false;
        $payload['provider_msg_id'] = '';
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $r = static::job($account, [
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

    /**
     * @param array<string,mixed> $account
     * @param array<string,mixed> $body
     * @return array{ok:bool,data:array<string,mixed>,error:string}
     */
    public static function job(array $account, array $body, bool $probe = false): array
    {
        $route = static::route($account);
        if (isset($route['error'])) {
            return ['ok' => false, 'data' => [], 'error' => (string)$route['error']];
        }
        $host = $route['host'];
        if ($probe && (int)($host['API_VERSION'] ?? 0) < 2) {
            EdgeHosts::probe($host);
            $host = EdgeHosts::find((int)$host['ID']) ?? $host;
        }
        $path = EdgeHosts::path($host, static::SERVICE, '/jobs');
        if ($path === null) {
            return ['ok' => false, 'data' => [], 'error' => 'edge_path'];
        }
        if ((string)$route['slot'] !== '') {
            $body['slot'] = (string)$route['slot'];
        }
        $op = (string)($body['op'] ?? '');
        $timeout = in_array($op, ['history', 'open'], true) ? 80 : 25;
        $r = EdgeHostClient::call($host, 'POST', $path, $body, $timeout);
        return [
            'ok' => !empty($r['ok']),
            'data' => is_array($r['data'] ?? null) ? $r['data'] : [],
            'error' => (string)($r['error'] ?? ''),
        ];
    }

    /**
     * @return list<array{host_id:int,host_name:string,slot:string,label:string,provider:string}>
     */
    public static function slotChoices(): array
    {
        if (!class_exists('EdgeHosts', false) || !EdgeHosts::available() || static::SERVICE === '') {
            return [];
        }
        $out = [];
        foreach (EdgeHosts::forService(static::SERVICE) as $host) {
            $st = static::liveStatus($host);
            foreach (static::slotsOf($st) as $slot) {
                $out[] = [
                    'host_id' => (int)$host['ID'],
                    'host_name' => (string)$host['NAME'],
                    'slot' => (string)$slot['id'],
                    'label' => (string)$slot['label'],
                    'provider' => static::PROVIDER,
                ];
            }
        }
        return $out;
    }

    public static function edgeHostsSectionHtml(string $titleKey, string $hintKey): string
    {
        $rows = [];
        if (!class_exists('EdgeHosts', false) || !EdgeHosts::available()) {
            return '';
        }
        foreach (EdgeHosts::all() as $host) {
            if (!EdgeHosts::serviceEnabled($host, static::SERVICE) && static::hostStatus($host) === []) {
                continue;
            }
            $st = static::liveStatus($host);
            $slots = is_array($st['slots'] ?? null) ? $st['slots'] : [];
            if ($slots === []) {
                $rows[] = '<li><strong>' . e((string)$host['NAME']) . '</strong>: '
                    . e(static::phaseLabel((string)($st['phase'] ?? ''), $st))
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
                    . ': ' . e(static::phaseLabel((string)($slot['phase'] ?? ''), $slot))
                    . '</li>';
            }
            $rows[] = '<li><strong>' . e((string)$host['NAME']) . '</strong><ul>' . $items . '</ul></li>';
        }
        $body = $rows === []
            ? '<p class="muted">' . te(static::MODULE . '.edge.none') . '</p>'
            : '<ul>' . implode('', $rows) . '</ul>';
        return '<section class="card"><h2>' . te($titleKey) . '</h2>'
            . '<p class="muted">' . te($hintKey) . '</p>'
            . $body . '</section>';
    }

    /**
     * @param array<string,mixed> $account
     * @return array{host:array<string,mixed>,slot:string}|array{error:string}
     */
    protected static function route(array $account): array
    {
        if (!class_exists('EdgeHosts', false) || !EdgeHosts::available()) {
            return ['error' => 'no_edge_host'];
        }
        $hostId = (int)($account['EDGE_HOST_ID'] ?? 0);
        $slot = strtolower(trim((string)($account['SLOT'] ?? '')));
        if ($hostId > 0) {
            $host = EdgeHosts::find($hostId);
            if ($host === null || (int)($host['ENABLED'] ?? 0) !== 1 || !EdgeHosts::serviceEnabled($host, static::SERVICE)) {
                return ['error' => 'no_edge_host'];
            }
            return ['host' => $host, 'slot' => $slot !== '' ? $slot : 'default'];
        }
        $hosts = EdgeHosts::forService(static::SERVICE);
        if ($hosts === []) {
            return ['error' => 'no_edge_host'];
        }
        if (count($hosts) > 1) {
            return ['error' => 'slot_unbound'];
        }
        $host = $hosts[0];
        $slots = static::slotsOf(static::liveStatus($host));
        if (count($slots) > 1) {
            return ['error' => 'slot_unbound'];
        }
        return ['host' => $host, 'slot' => $slots === [] ? '' : (string)$slots[0]['id']];
    }

    /**
     * @param array<string,mixed> $account
     * @return array<string,mixed>
     */
    public static function slotState(array $account): array
    {
        $route = static::route($account);
        if (isset($route['error'])) {
            return [];
        }
        $st = static::liveStatus($route['host']);
        $slot = (string)$route['slot'];
        foreach (is_array($st['slots'] ?? null) ? $st['slots'] : [] as $row) {
            if (is_array($row) && (string)($row['id'] ?? '') === $slot) {
                return $row;
            }
        }
        return $st;
    }

    /** @param array<string,mixed> $host @return array<string,mixed> */
    protected static function liveStatus(array $host): array
    {
        if ((int)($host['ENABLED'] ?? 0) !== 1) {
            return static::hostStatus($host);
        }
        $path = EdgeHosts::path($host, static::SERVICE, '/status');
        if ($path === null) {
            return static::hostStatus($host);
        }
        $r = EdgeHostClient::call($host, 'GET', $path, null, 8);
        if ($r['ok'] && is_array($r['data'])) {
            return $r['data'];
        }
        return static::hostStatus($host);
    }

    /** @param array<string,mixed> $host @return array<string,mixed> */
    protected static function hostStatus(array $host): array
    {
        return EdgeHosts::lastStatus($host, static::SERVICE);
    }

    /**
     * @param array<string,mixed> $st
     * @return list<array{id:string,label:string}>
     */
    protected static function slotsOf(array $st): array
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

    /** @param array<string,mixed> $st */
    protected static function phaseLabel(string $phase, array $st): string
    {
        $mod = static::MODULE;
        if (!empty($st['need_qr']) || !empty($st['need_login']) || $phase === 'need_qr' || $phase === 'need_login') {
            return t($mod . '.edge.need_login');
        }
        if (!empty($st['session_ready']) || $phase === 'ready') {
            $send = !empty($st['allow_send']) ? t($mod . '.edge.send_on') : t($mod . '.edge.send_off');
            return t($mod . '.edge.ready') . ' · ' . $send;
        }
        if ($phase === 'simulator') {
            return t($mod . '.edge.simulator');
        }
        $detail = trim((string)($st['detail'] ?? $phase));
        return $detail !== '' ? $detail : t($mod . '.edge.down');
    }
}
