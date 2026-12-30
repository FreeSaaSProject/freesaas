<?php
declare(strict_types=1);

/**
 * Device-token endpoints. The Mac posts personal messages as they arrive
 * and group messages in a batch. Outbound sends go the other way: FreeSaaS calls the edge host.
 */
final class MessagesWorker
{
    public static function handle(string $op): void
    {
        header('Content-Type: application/json; charset=utf-8');
        $device = MessagesDeviceAuth::authenticate();
        if ($device === null) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'invalid_device_token']);
            return;
        }
        $account = MessagesRepository::account((int)$device['USER_ID'], (int)$device['ACCOUNT_ID']);
        if ($account === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'account_missing']);
            return;
        }
        try {
            if ($op === 'hello') {
                echo json_encode([
                    'ok' => true,
                    'account_id' => (int)$account['ID'],
                    'provider' => (string)$account['PROVIDER'],
                    'user_id' => (int)$device['USER_ID'],
                ]);
                return;
            }
            $raw = file_get_contents('php://input');
            $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            if (!is_array($data)) {
                $data = [];
            }
            if ($op === 'sync' || $op === 'events') {
                $chats = is_array($data['chats'] ?? null) ? $data['chats'] : [];
                if ((string)$account['PROVIDER'] === 'max' && MessagesPolicy::mode($account) !== MessagesPolicy::CONNECTED) {
                    $chats = self::acceptedKinds($chats);
                } elseif (MessagesPolicy::mode($account) === MessagesPolicy::CONNECTED) {
                    $chats = self::acceptedConnected($account, $chats);
                }
                $historical = $op === 'sync' || !empty($data['historical']);
                $res = MessagesIngest::applyChats($account, $chats, $historical);
                echo json_encode(['ok' => true] + $res);
                return;
            }
            if ($op === 'outbox') {
                MessagesOutbox::expireLeases((int)$account['ID']);
                $items = MessagesOutbox::lease($device, (int)($_GET['limit'] ?? 10));
                $safe = [];
                foreach ($items as $row) {
                    $safe[] = [
                        'op_id' => (string)$row['OP_ID'],
                        'chat_ext' => (string)($row['chat_ext'] ?? ''),
                        'text' => (string)$row['TEXT'],
                        'reply_to' => (string)$row['REPLY_TO'],
                    ];
                }
                echo json_encode(['ok' => true, 'items' => $safe]);
                return;
            }
            if ($op === 'ack') {
                MessagesOutbox::ack(
                    $device,
                    (string)($data['op_id'] ?? ''),
                    !empty($data['ok']),
                    (string)($data['provider_msg_id'] ?? ''),
                    (string)($data['error'] ?? '')
                );
                echo json_encode(['ok' => true]);
                return;
            }
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'unknown_op']);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param list<mixed> $chats
     * @return list<array<string,mixed>>
     */
    private static function acceptedKinds(array $chats): array
    {
        $out = [];
        foreach ($chats as $chat) {
            if (!is_array($chat)) {
                continue;
            }
            $kind = (string)($chat['kind'] ?? '');
            if ($kind === 'direct' || $kind === 'bot' || $kind === 'group') {
                $out[] = $chat;
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $account
     * @param list<mixed> $chats
     * @return list<array<string,mixed>>
     */
    private static function acceptedConnected(array $account, array $chats): array
    {
        $out = [];
        foreach ($chats as $chat) {
            if (!is_array($chat)) {
                continue;
            }
            $kind = (string)($chat['kind'] ?? '');
            if (!in_array($kind, ['direct', 'bot', 'group', 'channel'], true)) {
                continue;
            }
            if (MessagesPolicy::accepts($account, $chat, false)) {
                $out[] = $chat;
            }
        }
        return $out;
    }
}
