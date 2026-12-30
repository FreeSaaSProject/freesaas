<?php
declare(strict_types=1);

final class MessagesAssistantPreview
{
    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onWritePreview(array $payload): array
    {
        $opId = (string)($payload['op_id'] ?? '');
        if (strpos($opId, 'messages.') !== 0) {
            return $payload;
        }
        $args = is_array($payload['args'] ?? null) ? $payload['args'] : [];
        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];
        if ($opId === 'messages.find.open') {
            $lines[] = t('messages.preview.open', [
                'name' => mb_substr(trim((string)($args['name'] ?? $args['peer_ext'] ?? '')), 0, 120, 'UTF-8'),
                'channel' => '',
            ]);
            $payload['handled'] = true;
        }
        if ($opId === 'messages.send' || $opId === 'messages.draft') {
            $chatId = (int)($args['chat_id'] ?? $args['id'] ?? 0);
            try {
                $chat = MessagesOwner::requireOwned(MessagesRepository::chat(MessagesOwner::userId(), $chatId));
                $account = MessagesRepository::account(MessagesOwner::userId(), (int)$chat['ACCOUNT_ID']);
                $lines[] = t('messages.preview.to', [
                    'chat' => (string)$chat['TITLE'],
                    'channel' => is_array($account) ? (string)$account['PROVIDER'] : '',
                    'account' => is_array($account) ? (string)$account['TITLE'] : '',
                ]);
                $lines[] = t('messages.preview.text', ['text' => mb_substr(trim((string)($args['text'] ?? '')), 0, 240, 'UTF-8')]);
            } catch (Throwable $e) {
                $lines[] = t('messages.err.not_found');
            }
            $payload['handled'] = true;
        }
        $payload['lines'] = $lines;
        return $payload;
    }
}
