<?php
declare(strict_types=1);

/** Public webhook handler for Telegram / Max (staff + client channels). */
final class BotWebhook
{
    public static function handle(string $platform, string $channel): void
    {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
            return;
        }

        $platform = strtolower(trim($platform));
        $channel = strtolower(trim($channel));
        $cfg = in_array($platform, BotsConfig::PLATFORMS, true) ? BotRegistry::channel($channel, $platform) : null;
        if ($cfg === null) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'unknown channel']);
            return;
        }

        if ($cfg['token'] === '') {
            http_response_code(503);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'token not configured']);
            return;
        }

        if (!self::verifySecret($platform, $cfg['webhook_secret'])) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'unauthorized']);
            return;
        }

        $raw = function_exists('request_raw_body') ? request_raw_body() : (string)file_get_contents('php://input');
        $update = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($update)) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'invalid json']);
            return;
        }

        $updateId = (int)($update['update_id'] ?? $update['updateId'] ?? 0);
        if ($updateId < 1 && $platform === 'max') {
            $updateId = BotWebhookUpdatesRepository::maxUpdateKey($update);
        }
        // Heavy handlers (media download) must finish even if the platform drops the connection.
        @ignore_user_abort(true);
        if ($updateId > 0 && !BotWebhookUpdatesRepository::claim($platform, $channel, $updateId)) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'deduped' => true]);
            return;
        }

        try {
            if ($platform === 'max') {
                self::handleMax($cfg, $update);
            } else {
                self::handleTelegram($cfg, $update);
            }
            if (random_int(1, 50) === 1) {
                BotWebhookUpdatesRepository::prune();
            }
        } catch (Throwable $e) {
            error_log('[bots.webhook] ' . $e->getMessage());
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true]);
    }

    private static function verifySecret(string $platform, string $expected): bool
    {
        if ($expected === '') {
            if (BotsConfig::allowUnsignedWebhooks()) {
                error_log('[bots.webhook] unsigned webhook accepted (allow_unsigned_webhooks=1)');

                return true;
            }
            error_log('[bots.webhook] rejected: empty webhook_secret (fail-closed)');

            return false;
        }
        if ($platform === 'max') {
            $got = (string)($_SERVER['HTTP_X_MAX_BOT_API_SECRET'] ?? '');

            return hash_equals($expected, $got);
        }
        $got = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');

        return hash_equals($expected, $got);
    }

    /** @param array{audience:string,platform:string,token:string,webhook_secret:string} $cfg */
    private static function handleTelegram(array $cfg, array $update): void
    {
        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $cq = $update['callback_query'];
            $chat = is_array($cq['message']['chat'] ?? null) ? $cq['message']['chat'] : [];
            $chatId = (string)($chat['id'] ?? $cq['from']['id'] ?? '');
            $chatType = strtolower(trim((string)($chat['type'] ?? '')));
            $isGroup = in_array($chatType, ['group', 'supergroup', 'channel'], true);
            $fromUserId = (string)($cq['from']['id'] ?? '');
            $data = (string)($cq['data'] ?? '');
            $callbackId = (string)($cq['id'] ?? '');
            // Identity = clicker in groups; dialog chat id in private.
            $identityId = $isGroup && $fromUserId !== '' ? $fromUserId : $chatId;
            $user = self::resolveUser($cfg['audience'], 'telegram', $identityId);
            if ($callbackId !== '') {
                BotClient::answerCallback('telegram', $cfg['token'], $callbackId);
            }
            $messageId = isset($cq['message']['message_id']) ? trim((string)$cq['message']['message_id']) : '';
            if ($isGroup && $chatId !== '' && class_exists('BotChatsRepository', false)) {
                $title = trim((string)($chat['title'] ?? ''));
                BotChatsRepository::remember('telegram', $chatId, $title);
            }
            self::processInbound($cfg, 'telegram', $chatId, $user, 'callback', [
                'callback_data' => $data,
                'callback_id' => $callbackId,
                'message_id' => $messageId !== '' ? $messageId : null,
                'from_user_id' => $fromUserId,
                'is_group' => $isGroup,
                'raw' => $cq,
            ]);
            return;
        }

        $msg = is_array($update['message'] ?? null) ? $update['message'] : null;
        if ($msg === null) {
            return;
        }
        $chat = is_array($msg['chat'] ?? null) ? $msg['chat'] : [];
        $chatId = (string)($chat['id'] ?? '');
        if ($chatId === '') {
            return;
        }
        $chatType = strtolower(trim((string)($chat['type'] ?? '')));
        $isGroup = in_array($chatType, ['group', 'supergroup', 'channel'], true);
        $fromUserId = (string)($msg['from']['id'] ?? '');
        if ($isGroup && class_exists('BotChatsRepository', false)) {
            BotChatsRepository::remember('telegram', $chatId, trim((string)($chat['title'] ?? '')));
        }

        if ($isGroup) {
            $identityId = $fromUserId !== '' ? $fromUserId : '';
            $user = $identityId !== '' ? self::resolveUser($cfg['audience'], 'telegram', $identityId) : null;
            $text = trim((string)($msg['text'] ?? ''));
            self::processInbound($cfg, 'telegram', $chatId, $user, $text !== '' ? 'text' : 'message', [
                'text' => $text,
                'from_user_id' => $fromUserId,
                'is_group' => true,
                'raw' => $msg,
            ]);
            return;
        }

        if (isset($msg['contact']) && is_array($msg['contact'])) {
            $phone = (string)($msg['contact']['phone_number'] ?? '');
            $fromId = (string)($msg['from']['id'] ?? '');
            $contactUid = isset($msg['contact']['user_id']) ? (string)$msg['contact']['user_id'] : '';
            self::withUiSession($cfg['audience'], null, static function () use ($cfg, $chatId, $phone, $fromId, $contactUid): void {
                if ($fromId === '' || $contactUid === '' || $contactUid !== $fromId) {
                    self::logAuth($cfg, 'telegram', $chatId, 'contact_not_own', BotIdentity::normalizePhone($phone) ?? '');
                    BotClient::sendUiMessage(
                        'telegram',
                        $cfg['token'],
                        $chatId,
                        t('bots.auth.contact_must_be_own'),
                        null,
                        '',
                        null,
                        $cfg['audience']
                    );
                    return;
                }
                self::tryLinkPhone($cfg, 'telegram', $chatId, $phone);
                $user = self::resolveUser($cfg['audience'], 'telegram', $chatId);
                self::afterClientLinked($cfg, 'telegram', $chatId, $user);
            });
            return;
        }

        $text = trim((string)($msg['text'] ?? ''));
        $user = self::resolveUser($cfg['audience'], 'telegram', $chatId);

        if ($text !== '' && ($text[0] === '/' || mb_strtolower($text) === 'start')) {
            if (stripos($text, '/start') === 0 || mb_strtolower($text) === 'start') {
                self::withUiSession($cfg['audience'], null, static function () use ($cfg, $chatId, $user): void {
                    self::afterClientLinked($cfg, 'telegram', $chatId, $user, 'start');
                });
                return;
            }
        }

        if ($user === null && $text !== '') {
            self::withUiSession($cfg['audience'], null, static function () use ($cfg, $chatId, $text): void {
                if (self::tryLinkCode($cfg, 'telegram', $chatId, $text)) {
                    $user = self::resolveUser($cfg['audience'], 'telegram', $chatId);
                    self::afterClientLinked($cfg, 'telegram', $chatId, $user);
                    return;
                }
                $normText = BotIdentity::normalizePhone($text);
                if ($normText !== null) {
                    self::logAuth($cfg, 'telegram', $chatId, 'phone_text_refused', $normText);
                    BotClient::sendUiMessage(
                        'telegram',
                        $cfg['token'],
                        $chatId,
                        t(($cfg['audience'] ?? '') === 'client'
                            ? 'bots.auth.phone_text_disabled_client'
                            : 'bots.auth.phone_text_disabled'),
                        null,
                        '',
                        null,
                        $cfg['audience']
                    );
                    return;
                }
                self::sendAuthPrompt($cfg, 'telegram', $chatId, null);
            });
            return;
        }

        self::processInbound($cfg, 'telegram', $chatId, $user, $text !== '' ? 'text' : 'message', [
            'text' => $text,
            'raw' => $msg,
        ]);
    }

    /** @param array{audience:string,platform:string,token:string,webhook_secret:string} $cfg */
    private static function handleMax(array $cfg, array $update): void
    {
        $type = (string)($update['update_type'] ?? $update['type'] ?? '');
        if ($type === 'bot_started') {
            self::handleMaxBotStarted($cfg, $update);
            return;
        }
        $callback = is_array($update['callback'] ?? null) ? $update['callback'] : null;
        if ($callback !== null || $type === 'message_callback') {
            $cb = $callback ?? (is_array($update['payload'] ?? null) ? $update['payload'] : []);
            $msg = is_array($update['message'] ?? null) ? $update['message'] : null;
            if ($msg === null && isset($cb['message']) && is_array($cb['message'])) {
                $msg = $cb['message'];
            }
            $ids = self::maxRouteIds($msg, $update, $cb);
            $chatId = $ids['chat_id'];
            $fromUserId = $ids['from_user_id'];
            $isGroup = $ids['is_group'];
            if ($chatId === '') {
                return;
            }
            $payload = (string)($cb['payload'] ?? $cb['callback_data'] ?? '');
            $callbackId = (string)($cb['callback_id'] ?? $cb['callbackId'] ?? $cb['id'] ?? '');
            $messageId = self::extractMaxMessageId($msg);
            // Identity = clicker / dialog user, never the group chat id.
            $user = self::resolveUser($cfg['audience'], 'max', $fromUserId !== '' ? $fromUserId : $chatId);
            if ($callbackId !== '') {
                BotClient::answerCallback('max', $cfg['token'], $callbackId);
            }
            if ($isGroup && $chatId !== '' && class_exists('BotChatsRepository', false)) {
                BotChatsRepository::remember('max', $chatId, '');
            }
            self::processInbound($cfg, 'max', $chatId, $user, 'callback', [
                'callback_data' => $payload,
                'callback_id' => $callbackId,
                'message_id' => $messageId,
                'from_user_id' => $fromUserId,
                'is_group' => $isGroup,
                'raw' => $cb,
            ]);
            return;
        }

        $msg = is_array($update['message'] ?? null) ? $update['message'] : null;
        if ($msg === null && isset($update['payload']) && is_array($update['payload'])) {
            $msg = $update['payload'];
        }
        if ($msg === null) {
            return;
        }
        $ids = self::maxRouteIds($msg, $update, null);
        $chatId = $ids['chat_id'];
        $fromUserId = $ids['from_user_id'];
        $isGroup = $ids['is_group'];
        if ($chatId === '') {
            return;
        }
        $text = trim((string)($msg['body']['text'] ?? $msg['text'] ?? ''));
        $user = self::resolveUser($cfg['audience'], 'max', $fromUserId !== '' ? $fromUserId : $chatId);

        // Group messages: never run dialog link/cabinet UX here — group plugins decide.
        if ($isGroup) {
            if (class_exists('BotChatsRepository', false)) {
                BotChatsRepository::remember('max', $chatId, '');
            }
            $linkMeta = class_exists('AssistantGroupsInbound', false) && is_array($msg)
                ? AssistantGroupsInbound::extractReplyLink($msg)
                : ['mid' => self::maxReplyToMid($msg), 'type' => '', 'sender_id' => '', 'sender_is_bot' => false];
            self::processInbound($cfg, 'max', $chatId, $user, $text !== '' ? 'text' : 'message', [
                'text' => $text,
                'from_user_id' => $fromUserId,
                'is_group' => true,
                'reply_to_mid' => (string)($linkMeta['mid'] ?? ''),
                'reply_link_type' => (string)($linkMeta['type'] ?? ''),
                'reply_link_sender_id' => (string)($linkMeta['sender_id'] ?? ''),
                'reply_link_sender_is_bot' => !empty($linkMeta['sender_is_bot']),
                'raw' => $msg,
            ]);
            return;
        }

        $contact = self::maxContactFromMessage($cfg, $msg, $fromUserId !== '' ? $fromUserId : $chatId);
        $contactPhone = (string)($msg['body']['contact']['vcf_phone'] ?? $msg['contact']['phone_number'] ?? '');
        if ($contact['verified'] !== null && $user === null && BotsConfig::maxContactLink()) {
            // «Share my contact» button: Max signs the card (hash), so the number is the sender's own.
            self::withUiSession($cfg['audience'], null, static function () use ($cfg, $chatId, $contact): void {
                self::tryLinkPhone($cfg, 'max', $chatId, (string)$contact['verified']);
                $linked = self::resolveUser($cfg['audience'], 'max', $chatId);
                if ($linked !== null) {
                    self::afterClientLinked($cfg, 'max', $chatId, $linked);
                }
            });
            return;
        }
        if ($contact['present'] && $user !== null) {
            self::withUiSession($cfg['audience'], null, static function () use ($cfg, $chatId, $user): void {
                self::afterClientLinked($cfg, 'max', $chatId, $user, 'start');
            });
            return;
        }
        if ($contact['present'] || $contactPhone !== '') {
            // Unsigned contact cards (forwarded / picked from the address book) are not proven to belong
            // to the sender. Staff may use a link code; clients must use the verified share-phone button.
            self::withUiSession($cfg['audience'], null, static function () use ($cfg, $chatId, $contactPhone): void {
                self::logAuth(
                    $cfg,
                    'max',
                    $chatId,
                    'contact_unsigned',
                    BotIdentity::normalizePhone($contactPhone) ?? ''
                );
                $isClient = ($cfg['audience'] ?? '') === 'client';
                $key = $isClient
                    ? (BotsConfig::maxContactLink() ? 'bots.auth.contact_unsigned_client' : 'bots.auth.prompt_client')
                    : (BotsConfig::maxContactLink() ? 'bots.auth.contact_unsigned' : 'bots.auth.use_link_code');
                BotClient::sendUiMessage(
                    'max',
                    $cfg['token'],
                    $chatId,
                    t($key),
                    null,
                    '',
                    null,
                    $cfg['audience']
                );
            });
            return;
        }

        if ($text !== '' && (stripos($text, '/start') === 0 || mb_strtolower($text) === 'start')) {
            self::withUiSession($cfg['audience'], null, static function () use ($cfg, $chatId, $user): void {
                self::afterClientLinked($cfg, 'max', $chatId, $user, 'start');
            });
            return;
        }
        if ($user === null && $text !== '') {
            self::withUiSession($cfg['audience'], null, static function () use ($cfg, $chatId, $text): void {
                if (self::tryLinkCode($cfg, 'max', $chatId, $text)) {
                    $user = self::resolveUser($cfg['audience'], 'max', $chatId);
                    self::afterClientLinked($cfg, 'max', $chatId, $user);
                    return;
                }
                $normText = BotIdentity::normalizePhone($text);
                if ($normText !== null) {
                    self::logAuth($cfg, 'max', $chatId, 'phone_text_refused', $normText);
                    $isClient = ($cfg['audience'] ?? '') === 'client';
                    $key = $isClient
                        ? 'bots.auth.phone_text_disabled_client'
                        : (BotsConfig::maxContactLink() ? 'bots.auth.contact_unsigned' : 'bots.auth.use_link_code');
                    BotClient::sendUiMessage(
                        'max',
                        $cfg['token'],
                        $chatId,
                        t($key),
                        null,
                        '',
                        null,
                        $cfg['audience']
                    );
                    return;
                }
                self::sendAuthPrompt($cfg, 'max', $chatId, null);
            });
            return;
        }
        self::processInbound($cfg, 'max', $chatId, $user, $text !== '' ? 'text' : 'message', [
            'text' => $text,
            'from_user_id' => $fromUserId,
            'is_group' => false,
            'raw' => $msg,
        ]);
    }

    /**
     * Contact attachment of a Max message. Only a card sent through the `request_contact` button carries
     * `hash` = HMAC-SHA256(bot token, vcf_info) — proof that the number is the sender's own in Max.
     *
     * @param array{token:string} $cfg
     * @param array<string,mixed> $msg
     * @return array{present:bool,verified:?string} verified = phone from the card, null unless signed and sent by that user
     */
    public static function maxContactFromMessage(array $cfg, array $msg, string $senderId): array
    {
        $out = ['present' => false, 'verified' => null];
        $attachments = $msg['body']['attachments'] ?? $msg['attachments'] ?? [];
        if (!is_array($attachments)) {
            return $out;
        }
        foreach ($attachments as $att) {
            if (!is_array($att) || (string)($att['type'] ?? '') !== 'contact' || !is_array($att['payload'] ?? null)) {
                continue;
            }
            $out['present'] = true;
            $p = $att['payload'];
            $vcf = (string)($p['vcf_info'] ?? '');
            $hash = strtolower(trim((string)($p['hash'] ?? '')));
            $token = (string)($cfg['token'] ?? '');
            if ($vcf === '' || $hash === '' || $token === '') {
                return $out;
            }
            if (!hash_equals(hash_hmac('sha256', $vcf, $token), $hash)) {
                return $out;
            }
            $cardUser = (string)($p['max_info']['user_id'] ?? '');
            if ($senderId === '' || ($cardUser !== '' && $cardUser !== $senderId)) {
                return $out;
            }
            if (preg_match('/^TEL[^:\r\n]*:([^\r\n]+)/mi', $vcf, $m) === 1 && trim($m[1]) !== '') {
                $out['verified'] = trim($m[1]);
            }
            return $out;
        }
        return $out;
    }

    /**
     * Max «Start» button: `bot_started` carries no message, only `user` (+ optional deep-link `payload`).
     * Behaves like a typed /start: cabinet for a linked user, auth prompt otherwise; a payload that
     * looks like a link code links the chat (t.me-style `?start=CODE` deep link).
     *
     * @param array{audience:string,platform:string,token:string,webhook_secret:string,code:string} $cfg
     * @param array<string,mixed> $update
     */
    private static function handleMaxBotStarted(array $cfg, array $update): void
    {
        $user = is_array($update['user'] ?? null) ? $update['user'] : [];
        // Dialogs are addressed by the human's user id (same as maxRouteIds for 1:1 chats).
        $chatId = trim((string)($user['user_id'] ?? $update['user_id'] ?? ''));
        if ($chatId === '') {
            return;
        }
        $startPayload = trim((string)($update['payload'] ?? ''));
        $resolved = self::resolveUser($cfg['audience'], 'max', $chatId);
        self::withUiSession($cfg['audience'], null, static function () use ($cfg, $chatId, $startPayload, $resolved): void {
            $who = $resolved;
            if ($who === null && $startPayload !== '' && self::tryLinkCode($cfg, 'max', $chatId, $startPayload)) {
                $who = self::resolveUser($cfg['audience'], 'max', $chatId);
            }
            self::afterClientLinked($cfg, 'max', $chatId, $who, 'start');
        });
    }

    /** @param array<string,mixed>|null $msg */
    private static function maxReplyToMid(?array $msg): string
    {
        if ($msg === null) {
            return '';
        }
        $link = is_array($msg['link'] ?? null) ? $msg['link'] : null;
        if ($link === null) {
            return '';
        }
        $linked = is_array($link['message'] ?? null) ? $link['message'] : null;
        if ($linked !== null) {
            $mid = (string)($linked['body']['mid'] ?? $linked['body']['message_id'] ?? $linked['mid'] ?? '');
            if ($mid !== '') {
                return $mid;
            }
        }
        foreach (['mid', 'message_id', 'messageId'] as $k) {
            $v = trim((string)($link[$k] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    /**
     * Split Max dialog vs group: reply target (chat_id) vs identity (from_user_id).
     *
     * @param array<string,mixed>|null $msg
     * @param array<string,mixed> $update
     * @param array<string,mixed>|null $cb
     * @return array{chat_id:string,from_user_id:string,is_group:bool}
     */
    private static function maxRouteIds(?array $msg, array $update, ?array $cb): array
    {
        $recipientChatId = '';
        $recipientUserId = '';
        $chatType = '';
        if (is_array($msg)) {
            $recipientChatId = (string)($msg['recipient']['chat_id'] ?? '');
            $recipientUserId = (string)($msg['recipient']['user_id'] ?? '');
            $chatType = (string)($msg['recipient']['chat_type'] ?? '');
        }
        if ($recipientChatId === '' && isset($update['chat_id'])) {
            $recipientChatId = (string)$update['chat_id'];
        }
        $senderId = '';
        if (is_array($msg)) {
            $senderId = (string)($msg['sender']['user_id'] ?? '');
        }
        if ($cb !== null) {
            $clicker = (string)($cb['user']['user_id'] ?? $cb['user_id'] ?? '');
            if ($clicker !== '') {
                $senderId = $clicker;
            }
        }

        $isGroup = false;
        if ($chatType === 'chat' || $chatType === 'channel') {
            $isGroup = true;
        } elseif ($recipientChatId !== '' && isset($recipientChatId[0]) && $recipientChatId[0] === '-') {
            $isGroup = true;
        } elseif ($recipientChatId !== '' && $recipientUserId === '') {
            $isGroup = true;
        }

        if ($isGroup) {
            $chatId = $recipientChatId !== '' ? $recipientChatId : (string)($update['chat_id'] ?? '');
            return [
                'chat_id' => $chatId,
                'from_user_id' => $senderId,
                'is_group' => true,
            ];
        }

        // Dialog: reply to the human user id.
        $dialogId = $senderId !== '' ? $senderId : ($recipientUserId !== '' ? $recipientUserId : '');
        return [
            'chat_id' => $dialogId,
            'from_user_id' => $dialogId,
            'is_group' => false,
        ];
    }

    /**
     * @param array{audience:string,platform:string,token:string,webhook_secret:string} $cfg
     * @param array<string,mixed>|null $user
     * @param array<string,mixed> $extra
     */
    private static function processInbound(
        array $cfg,
        string $platform,
        string $chatId,
        ?array $user,
        string $kind,
        array $extra
    ): void {
        $messageId = isset($extra['message_id']) ? trim((string)$extra['message_id']) : '';
        $mid = $messageId !== '' ? $messageId : null;
        self::withUiSession($cfg['audience'], $mid, static function () use ($cfg, $platform, $chatId, $user, $kind, $extra, $mid): void {
            $isGroup = !empty($extra['is_group']);
            $payload = [
                'audience' => $cfg['audience'],
                'bot' => $cfg['code'],
                'platform' => $platform,
                'chat_id' => $chatId,
                'user' => $user,
                'kind' => $kind,
                'token' => $cfg['token'],
                'callback_data' => (string)($extra['callback_data'] ?? ''),
                'callback_id' => (string)($extra['callback_id'] ?? ''),
                'text' => (string)($extra['text'] ?? ''),
                'message_id' => $mid,
                'from_user_id' => (string)($extra['from_user_id'] ?? ''),
                'reply_to_mid' => (string)($extra['reply_to_mid'] ?? ''),
                'reply_link_type' => (string)($extra['reply_link_type'] ?? ''),
                'reply_link_sender_id' => (string)($extra['reply_link_sender_id'] ?? ''),
                'reply_link_sender_is_bot' => !empty($extra['reply_link_sender_is_bot']),
                'is_group' => $isGroup,
                'raw' => $extra['raw'] ?? null,
                'handled' => false,
            ];
            // Dedicated (purpose-pinned) bots serve only their own plugins: no global inbound listeners.
            if (BotRegistry::isGeneric($cfg)) {
                $payload = EventBus::emit('bots.inbound', $payload);
            }
            if (!is_array($payload)) {
                $payload = [];
            }
            if (!empty($payload['handled'])) {
                return;
            }

            // Unhandled group traffic: stay silent (no cabinet spam).
            if ($isGroup) {
                return;
            }

            $payloadMid = isset($payload['message_id']) ? trim((string)$payload['message_id']) : '';
            $payloadMid = $payloadMid !== '' ? $payloadMid : $mid;

            if ($kind === 'callback' && (string)($payload['callback_data'] ?? '') === 'cabinet') {
                // Messenger bots have no product cabinet — ignore leftover «Menu» presses.
                if (
                    ($cfg['audience'] ?? '') === 'client'
                    && class_exists('ClientMessengerHandoff', false)
                    && ClientMessengerHandoff::servesBot($cfg, $platform)
                ) {
                    return;
                }
                self::afterClientLinked($cfg, $platform, $chatId, $user, 'start', $payloadMid);
                return;
            }

            if ($user === null) {
                if ($cfg['audience'] === 'client' && ($kind === 'text' || $kind === 'message')
                    && trim((string)($payload['text'] ?? '')) !== ''
                    && class_exists('BotInboundRepository', false)
                ) {
                    BotInboundRepository::add([
                        'platform' => $platform,
                        'bot_code' => (string)$cfg['code'],
                        'chat_id' => $chatId,
                        'client_id' => 0,
                        'direction' => 'in',
                        'text' => (string)$payload['text'],
                        'external_mid' => (string)($payloadMid ?? ''),
                    ]);
                }
                self::sendAuthPrompt($cfg, $platform, $chatId, $payloadMid);
                return;
            }

            $ctx = [
                'audience' => $cfg['audience'],
                'bot' => $cfg['code'],
                'platform' => $platform,
                'chat_id' => $chatId,
                'user' => $user,
                'token' => $cfg['token'],
                'callback_data' => (string)($payload['callback_data'] ?? ''),
                'callback_id' => (string)($payload['callback_id'] ?? ''),
                'text' => (string)($payload['text'] ?? ''),
                'message_id' => $payloadMid,
                'raw' => $payload['raw'] ?? null,
            ];
            $handled = BotPlugins::dispatch($kind, $ctx);
            if (!$handled && $kind === 'callback' && (string)$ctx['callback_data'] === 'cabinet') {
                if (
                    ($cfg['audience'] ?? '') === 'client'
                    && class_exists('ClientMessengerHandoff', false)
                    && ClientMessengerHandoff::servesBot($cfg, $platform)
                ) {
                    return;
                }
                self::afterClientLinked($cfg, $platform, $chatId, $user, 'start', $payloadMid);
                return;
            }
            // Messenger text is handled by ClientMessengerHandoff plugin; do not fall through to
            // onClientLinked (that re-sends «chat linked»). Other bots keep cabinet on idle.
            if (
                !$handled
                && ($kind === 'text' || $kind === 'callback')
                && !(
                    ($cfg['audience'] ?? '') === 'client'
                    && class_exists('ClientMessengerHandoff', false)
                    && ClientMessengerHandoff::servesBot($cfg, $platform)
                )
            ) {
                self::afterClientLinked($cfg, $platform, $chatId, $user, 'start', $payloadMid);
            }
        });
    }

    /**
     * Messenger-purpose client bots: open ticket/deal + wake AI (no empty cabinet).
     * Other client/staff bots keep the generic cabinet.
     *
     * @param array{audience:string,platform:string,token:string,webhook_secret:string,code?:string} $cfg
     * @param array<string,mixed>|null $user
     */
    private static function afterClientLinked(
        array $cfg,
        string $platform,
        string $chatId,
        ?array $user,
        string $reason = 'linked',
        ?string $messageId = null
    ): void {
        if (
            $user !== null
            && ($cfg['audience'] ?? '') === 'client'
            && class_exists('ClientMessengerHandoff', false)
            && ClientMessengerHandoff::servesBot($cfg, $platform)
        ) {
            ClientMessengerHandoff::onClientLinked($cfg, $platform, $chatId, $user, $reason);
            return;
        }
        self::sendCabinetOrAuth($cfg, $platform, $chatId, $user, $messageId);
    }

    /** @param callable():void $fn */
    private static function withUiSession(string $audience, ?string $messageId, callable $fn): void
    {
        BotClient::beginUiSession($audience, $messageId);
        try {
            $fn();
        } finally {
            BotClient::endUiSession();
        }
    }

    /**
     * @param array{audience:string,platform:string,token:string,webhook_secret:string} $cfg
     * @param array<string,mixed>|null $user
     */
    private static function sendCabinetOrAuth(
        array $cfg,
        string $platform,
        string $chatId,
        ?array $user,
        ?string $messageId = null
    ): void {
        if ($user === null) {
            self::sendAuthPrompt($cfg, $platform, $chatId, $messageId);
            return;
        }
        if (class_exists('BotChatState', false)) {
            BotChatState::clear(
                BotLinksRepository::audienceToSource($cfg['audience']),
                $platform,
                $chatId
            );
        }
        $name = (string)($user['name'] ?? '');
        $text = t('bots.cabinet.hello', ['name' => $name !== '' ? $name : '#' . (int)($user['id'] ?? 0)]);
        $markup = BotPlugins::collectCabinet([
            'audience' => $cfg['audience'],
            'bot' => $cfg['code'],
            'platform' => $platform,
            'user' => $user,
            'chat_id' => $chatId,
        ]);
        BotClient::sendUiMessage(
            $platform,
            $cfg['token'],
            $chatId,
            $text,
            $markup,
            '',
            $messageId,
            $cfg['audience']
        );
    }

    /** @param array{audience:string,platform:string,token:string,webhook_secret:string} $cfg */
    private static function sendAuthPrompt(
        array $cfg,
        string $platform,
        string $chatId,
        ?string $messageId = null
    ): void {
        $isClient = ($cfg['audience'] ?? '') === 'client';
        // Link codes are a staff break-glass path — never advertise them to clients.
        if ($isClient) {
            $text = $platform === 'max' && BotsConfig::maxContactLink()
                ? t('bots.auth.prompt_max_client')
                : t('bots.auth.prompt_client');
            $markup = null;
            if ($platform === 'max' && BotsConfig::maxContactLink()) {
                $markup = [
                    'inline_keyboard' => [[
                        ['text' => t('bots.auth.share_contact'), 'request_contact' => true],
                    ]],
                ];
            } elseif ($platform === 'telegram') {
                $markup = [
                    'keyboard' => [[
                        ['text' => t('bots.auth.share_contact'), 'request_contact' => true],
                    ]],
                    'resize_keyboard' => true,
                    'one_time_keyboard' => true,
                ];
            }
            BotClient::sendUiMessage(
                $platform,
                $cfg['token'],
                $chatId,
                $text,
                $markup,
                '',
                $messageId,
                $cfg['audience']
            );
            return;
        }

        $text = t('bots.auth.prompt');
        $markup = [
            'inline_keyboard' => [[
                ['text' => t('bots.auth.send_phone_hint'), 'callback_data' => 'auth_hint'],
            ]],
        ];
        if ($platform === 'max' && BotsConfig::maxContactLink()) {
            $text = t('bots.auth.prompt_max');
            array_unshift($markup['inline_keyboard'], [
                ['text' => t('bots.auth.share_contact'), 'request_contact' => true],
            ]);
        }
        if ($platform === 'telegram') {
            $markup = [
                'keyboard' => [[
                    ['text' => t('bots.auth.share_contact'), 'request_contact' => true],
                ]],
                'resize_keyboard' => true,
                'one_time_keyboard' => true,
            ];
        }
        BotClient::sendUiMessage(
            $platform,
            $cfg['token'],
            $chatId,
            $text,
            $markup,
            '',
            $messageId,
            $cfg['audience']
        );
    }

    /**
     * @param array{audience:string,platform:string,token:string,webhook_secret:string} $cfg
     */
    private static function tryLinkCode(array $cfg, string $platform, string $chatId, string $text): bool
    {
        // One-time codes are for staff bots only (clients link by verified phone contact).
        if (($cfg['audience'] ?? '') === 'client') {
            return false;
        }
        if (!class_exists('BotLinkCodesRepository', false) || !BotLinkCodesRepository::tableReady()) {
            return false;
        }
        if (!BotLinkCodesRepository::looksLikeCode($text)) {
            return false;
        }
        $channel = $cfg['audience'];
        if (BotLinkCodesRepository::isChatLocked($platform, $channel, $chatId)) {
            self::logAuth($cfg, $platform, $chatId, 'code_chat_locked');
            BotClient::sendUiMessage(
                $platform,
                $cfg['token'],
                $chatId,
                t('bots.auth.code_chat_locked'),
                null,
                '',
                null,
                $cfg['audience']
            );

            return true;
        }

        $wantSource = BotLinksRepository::audienceToSource($cfg['audience']);
        $consumed = BotLinkCodesRepository::consume($text, $wantSource);
        if (empty($consumed['ok'])) {
            $reason = (string)($consumed['reason'] ?? 'not_found');
            if ($reason !== 'wrong_audience' && $reason !== 'shape') {
                BotLinkCodesRepository::registerCodeMiss($text);
            }
            $locked = BotLinkCodesRepository::recordChatFail($platform, $channel, $chatId);
            $outcome = $locked
                ? 'code_chat_locked'
                : ($reason === 'wrong_audience' ? 'code_wrong_audience' : 'code_invalid');
            self::logAuth($cfg, $platform, $chatId, $outcome, '', 'reason=' . $reason);
            $msg = $locked
                ? t('bots.auth.code_chat_locked')
                : ($reason === 'wrong_audience'
                    ? t('bots.auth.code_wrong_audience')
                    : t('bots.auth.code_invalid'));
            BotClient::sendUiMessage(
                $platform,
                $cfg['token'],
                $chatId,
                $msg,
                null,
                '',
                null,
                $cfg['audience']
            );

            return true;
        }

        BotLinkCodesRepository::clearChatFails($platform, $channel, $chatId);
        $entityId = (int)$consumed['id_entity'];
        $result = $cfg['audience'] === 'client'
            ? BotIdentity::bindClient($entityId, $platform, $chatId)
            : BotIdentity::bindStaff($entityId, $platform, $chatId);
        if ($result === 'conflict') {
            self::logAuth($cfg, $platform, $chatId, 'link_conflict', '', 'code entity#' . $entityId);
            BotClient::sendUiMessage(
                $platform,
                $cfg['token'],
                $chatId,
                t('bots.auth.link_conflict'),
                null,
                '',
                null,
                $cfg['audience']
            );

            return true;
        }
        if ($result !== 'ok') {
            self::logAuth($cfg, $platform, $chatId, 'link_failed', '', 'code entity#' . $entityId);
            BotClient::sendUiMessage(
                $platform,
                $cfg['token'],
                $chatId,
                t('bots.auth.link_failed'),
                null,
                '',
                null,
                $cfg['audience']
            );

            return true;
        }
        self::logAuth($cfg, $platform, $chatId, 'linked', '', 'code entity#' . $entityId);
        BotClient::sendUiMessage(
            $platform,
            $cfg['token'],
            $chatId,
            t('bots.auth.linked'),
            null,
            '',
            null,
            $cfg['audience']
        );

        return true;
    }

    /** @param array{audience:string,platform:string,token:string,webhook_secret:string,code?:string} $cfg */
    private static function tryLinkPhone(array $cfg, string $platform, string $chatId, string $phoneRaw): void
    {
        $tel = BotIdentity::normalizePhone($phoneRaw);
        if ($tel === null) {
            self::logAuth($cfg, $platform, $chatId, 'bad_phone', substr(trim($phoneRaw), 0, 16));
            BotClient::sendUiMessage(
                $platform,
                $cfg['token'],
                $chatId,
                t('bots.auth.bad_phone'),
                null,
                '',
                null,
                $cfg['audience']
            );
            return;
        }
        if ($cfg['audience'] === 'client') {
            $row = BotIdentity::findClientByPhone($tel);
            if ($row === null && class_exists('ClientMessengerHandoff', false) && ClientMessengerHandoff::autoCreateOnContact()) {
                $row = self::autoCreateClientFromContact($tel, $cfg, $platform, $chatId);
            }
            if ($row === null) {
                $hint = class_exists('BotAuthLogRepository', false)
                    ? BotAuthLogRepository::clientPhoneHint($tel)
                    : '';
                self::logAuth($cfg, $platform, $chatId, 'client_not_found', $tel, $hint);
                BotClient::sendUiMessage(
                    $platform,
                    $cfg['token'],
                    $chatId,
                    t('bots.auth.client_not_found'),
                    null,
                    '',
                    null,
                    $cfg['audience']
                );
                return;
            }
            $result = BotIdentity::bindClient((int)$row['id'], $platform, $chatId);
            if ($result === 'ok' && class_exists('BotInboundRepository', false)) {
                BotInboundRepository::backfillClientId($platform, $chatId, (int)$row['id']);
            }
            self::logAuth(
                $cfg,
                $platform,
                $chatId,
                $result === 'ok' ? 'linked' : ($result === 'conflict' ? 'link_conflict' : 'link_failed'),
                $tel,
                'client#' . (int)$row['id']
            );
            self::replyBindResult($cfg, $platform, $chatId, $result);
            return;
        }
        $row = BotIdentity::findStaffByPhone($tel);
        if ($row === null) {
            $hint = class_exists('BotAuthLogRepository', false)
                ? BotAuthLogRepository::staffPhoneHint($tel)
                : '';
            self::logAuth($cfg, $platform, $chatId, 'staff_not_found', $tel, $hint);
            BotClient::sendUiMessage(
                $platform,
                $cfg['token'],
                $chatId,
                t('bots.auth.staff_not_found'),
                null,
                '',
                null,
                $cfg['audience']
            );
            return;
        }
        $result = BotIdentity::bindStaff((int)$row['id'], $platform, $chatId);
        self::logAuth(
            $cfg,
            $platform,
            $chatId,
            $result === 'ok' ? 'linked' : ($result === 'conflict' ? 'link_conflict' : 'link_failed'),
            $tel,
            'staff#' . (int)$row['id']
        );
        self::replyBindResult($cfg, $platform, $chatId, $result);
    }

    /**
     * @param array{audience:string,platform:string,token:string,webhook_secret:string,code?:string} $cfg
     */
    private static function logAuth(
        array $cfg,
        string $platform,
        string $chatId,
        string $outcome,
        string $phone = '',
        string $detail = ''
    ): void {
        if (!class_exists('BotAuthLogRepository', false)) {
            return;
        }
        BotAuthLogRepository::add([
            'audience' => (string)($cfg['audience'] ?? ''),
            'platform' => $platform,
            'bot_code' => (string)($cfg['code'] ?? ''),
            'chat_id' => $chatId,
            'outcome' => $outcome,
            'phone' => $phone,
            'detail' => $detail,
        ]);
    }

    /**
     * Create an enabled unverified client from a verified messenger contact card.
     *
     * @param array{audience:string,platform:string,token:string,webhook_secret:string} $cfg
     * @return array<string,mixed>|null
     */
    private static function autoCreateClientFromContact(
        string $tel,
        array $cfg,
        string $platform,
        string $chatId,
        string $displayName = ''
    ): ?array {
        if (!class_exists('ClientsRepository', false) || $tel === '') {
            return null;
        }
        $name = trim($displayName);
        if ($name === '') {
            $name = $tel;
        }
        try {
            $id = ClientsRepository::create(ClientsRepository::dataFromPost([
                'name' => $name,
                'tel' => $tel,
                'enabled' => 1,
                'trust_tier' => ClientsRepository::TRUST_UNVERIFIED,
            ]));
            if ($id < 1) {
                return null;
            }
            if (class_exists('ClientIdentity', false) && $platform !== '' && $chatId !== '') {
                ClientIdentity::syncChannel($id, $platform, $chatId);
            }
            return BotIdentity::findClientByPhone($tel);
        } catch (Throwable $e) {
            error_log('[bots] autoCreateClientFromContact: ' . $e->getMessage());
            return null;
        }
    }

    /** @param array{audience:string,platform:string,token:string,webhook_secret:string,code?:string} $cfg */
    private static function replyBindResult(array $cfg, string $platform, string $chatId, string $result): void
    {
        if ($result === 'ok') {
            // client_messenger: afterClientLinked / onClientLinked already greets — skip
            // «Linked. Opening menu…» (+ chrome Menu button).
            if (
                ($cfg['audience'] ?? '') === 'client'
                && class_exists('ClientMessengerHandoff', false)
                && ClientMessengerHandoff::servesBot($cfg, $platform)
            ) {
                return;
            }
            BotClient::sendUiMessage(
                $platform,
                $cfg['token'],
                $chatId,
                t('bots.auth.linked'),
                null,
                '',
                null,
                $cfg['audience']
            );
            return;
        }
        $msg = $result === 'conflict'
            ? t('bots.auth.link_conflict')
            : t('bots.auth.link_failed');
        BotClient::sendUiMessage(
            $platform,
            $cfg['token'],
            $chatId,
            $msg,
            null,
            '',
            null,
            $cfg['audience']
        );
    }

    /** @param array<string,mixed>|null $msg */
    private static function extractMaxMessageId(?array $msg): ?string
    {
        if ($msg === null) {
            return null;
        }
        if (isset($msg['body']['mid']) && (string)$msg['body']['mid'] !== '') {
            return (string)$msg['body']['mid'];
        }
        if (isset($msg['mid']) && (string)$msg['mid'] !== '') {
            return (string)$msg['mid'];
        }
        if (isset($msg['id']) && (string)$msg['id'] !== '') {
            return (string)$msg['id'];
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private static function resolveUser(string $audience, string $platform, string $chatId): ?array
    {
        if ($audience === 'client') {
            return BotIdentity::findClientByChat($platform, $chatId);
        }
        return BotIdentity::findStaffByChat($platform, $chatId);
    }
}
