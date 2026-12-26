<?php
declare(strict_types=1);

/**
 * Public enqueue helper + EventBus listener for bots.send / notify.send.
 */
final class BotSend
{
    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onSend($payload): array
    {
        if (!is_array($payload)) {
            return ['handled' => false, 'error' => 'invalid payload'];
        }
        if (!empty($payload['handled']) && (int)($payload['queued_id'] ?? 0) > 0) {
            return $payload;
        }
        try {
            $id = BotSendsRepository::enqueue([
                'audience' => (string)($payload['audience'] ?? $payload['channel'] ?? 'staff'),
                'user_id' => (int)($payload['user_id'] ?? 0),
                'client_id' => (int)($payload['client_id'] ?? 0),
                'text' => (string)($payload['text'] ?? ''),
                'name' => (string)($payload['name'] ?? ''),
                'dtsend' => (int)($payload['dtsend'] ?? 0),
                'deadline' => (int)($payload['deadline'] ?? 0),
                'id_event' => (int)($payload['id_event'] ?? 0),
                'id_data' => (int)($payload['id_data'] ?? 0),
                'type' => (int)($payload['type'] ?? 11),
                'chat_id' => (string)($payload['chat_id'] ?? ''),
                'platform' => (string)($payload['platform'] ?? ''),
                'dedupe_key' => (string)($payload['dedupe_key'] ?? ''),
                'bot' => (string)($payload['bot'] ?? ''),
                'purpose' => (string)($payload['purpose'] ?? ''),
                'buttons' => is_array($payload['buttons'] ?? null) ? $payload['buttons'] : null,
                'images' => is_array($payload['images'] ?? null) ? $payload['images'] : null,
                'id_operator' => (int)($payload['id_operator'] ?? Auth::userId()),
            ]);
            $payload['queued_id'] = $id;
            $payload['handled'] = true;
            $payload['error'] = '';
        } catch (Throwable $e) {
            $payload['handled'] = false;
            $payload['error'] = $e->getMessage();
            $payload['queued_id'] = 0;
        }
        return $payload;
    }

    /**
     * Convenience for domain modules.
     *
     * @param array<string,mixed> $opts
     */
    public static function enqueue(array $opts): int
    {
        if (class_exists(AiEmpQaContext::class, false) && AiEmpQaContext::blocksSideEffects()) {
            // QA dry-run blocks client-facing bots only. Staff / ai_employees purpose stays live
            // so manager Max still gets task.pushed / qa.replied debug acks.
            $audience = (string)($opts['audience'] ?? '');
            $purpose = (string)($opts['purpose'] ?? '');
            $staffChannel = $audience === 'staff'
                || $purpose === 'staff'
                || $purpose === 'ai_employees';
            if (!$staffChannel) {
                AiEmpQaContext::noteBlocked('bot_send');
                AiEmpQaContext::noteDryRun('bot_send', [
                    'ok' => true,
                    'dry_run' => true,
                    'qa' => true,
                    'queued_id' => 0,
                    'message' => 'qa_bot_send_simulated',
                ]);
                return 0;
            }
        }
        $res = EventBus::emit('bots.send', $opts);
        if (is_array($res) && (int)($res['queued_id'] ?? 0) > 0) {
            return (int)$res['queued_id'];
        }
        return BotSendsRepository::enqueue($opts);
    }

    /**
     * Takes the buttons off a message sent through the queue; the text stays. One attempt: afterwards the row
     * has no buttons either. A row sent to both messengers keeps only the Max message id.
     */
    public static function dropButtons(int $sendId): bool
    {
        $row = BotSendsRepository::find($sendId);
        $mid = trim((string)($row['PLATFORM_MSG_ID'] ?? ''));
        if ($row === null || $mid === '') {
            return false;
        }
        $audience = BotSendsRepository::sourceToAudience((int)$row['BOT_SOURCE']);
        $platform = strpos($mid, 'mid.') === 0 ? 'max' : 'telegram';
        $userId = (int)$row['ID_USER'];
        $chatId = BotSendsRepository::normalizePlatform((string)($row['PLATFORM'] ?? '')) !== ''
            ? trim((string)$row['CHAT_ID'])
            : (string)($audience === 'client' ? BotIdentity::clientTargets($userId) : BotIdentity::staffTargets($userId))[$platform];
        $res = BotClient::clearMessageKeyboard($platform, BotDrain::token(trim((string)($row['BOT_CODE'] ?? '')), $audience, $platform), $chatId, $mid);
        BotSendsRepository::forgetButtons($sendId);

        return $res['ok'];
    }
}
